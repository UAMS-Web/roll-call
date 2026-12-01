<?php

/**
 * Gravity Forms events (class integration). Loaded only when Gravity Forms is active.
 *
 * Form titles and IDs only. Never entry values, field labels, notification bodies, or the
 * addresses in notification To, From, CC, and BCC settings.
 *
 * Hooks confirmed against Gravity Forms 3.1.2 (see docs/event-catalog.md).
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Gravity Forms integration.
 */
class Rollcall_Gravity_Forms
{
    /**
     * Forms already recorded as saved in this request. The form editor fires
     * gform_after_save_form and also writes display_meta, which fires
     * gform_post_update_form_meta.
     *
     * @var array<int, bool>
     */
    private static $saved = [];

    /**
     * Forms whose notifications were already recorded in this request.
     *
     * @var array<int, bool>
     */
    private static $notified = [];

    /**
     * Titles read before a delete, keyed by form ID.
     *
     * @var array<int, string>
     */
    private static $titles = [];

    /**
     * Registers hooks.
     */
    public static function init()
    {
        add_action('gform_after_save_form', [__CLASS__, 'on_after_save_form'], 10, 2);
        add_action('gform_post_update_form_meta', [__CLASS__, 'on_update_form_meta'], 10, 3);
        add_action('gform_before_delete_form', [__CLASS__, 'remember_title'], 10, 1);
        add_action('gform_after_delete_form', [__CLASS__, 'on_after_delete_form'], 10, 1);
        add_action('gform_post_form_trashed', [__CLASS__, 'on_trashed'], 10, 1);
        add_action('gform_post_form_restored', [__CLASS__, 'on_restored'], 10, 1);
        add_action('gform_post_export_entries', [__CLASS__, 'on_export'], 10, 5);
    }

    /**
     * Form saved in the form editor.
     *
     * @param  array  $form  Form meta.
     * @param  bool  $is_new  Whether the form was just created.
     */
    public static function on_after_save_form($form, $is_new = false)
    {
        $form_id = is_array($form) && isset($form['id']) ? (int) $form['id'] : 0;
        self::record_saved($form_id, is_array($form) && isset($form['title']) ? (string) $form['title'] : '', (bool) $is_new);
    }

    /**
     * Form meta written by any path (editor, GFAPI, import). display_meta means the
     * form itself changed; notifications means its notifications changed.
     *
     * @param  mixed  $meta  The meta that was written.
     * @param  int  $form_id  Form ID.
     * @param  string  $meta_name  display_meta, notifications, or confirmations.
     */
    public static function on_update_form_meta($meta, $form_id, $meta_name = '')
    {
        $form_id = (int) $form_id;
        if ($meta_name === 'display_meta') {
            $title = is_array($meta) && isset($meta['title']) ? (string) $meta['title'] : '';
            self::record_saved($form_id, $title, false);

            return;
        }
        if ($meta_name !== 'notifications' || $form_id <= 0 || isset(self::$notified[$form_id])) {
            return;
        }
        self::$notified[$form_id] = true;
        $summary = self::notification_summary($meta);
        Rollcall_Collector::record(
            'gf.notification_changed',
            'integration',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => 'gf_form',
                'object_id' => $form_id,
                'object_label' => self::title($form_id),
                'meta' => $summary,
            ]
        );
    }

    /**
     * Counts and names only: never recipients, senders, subjects, or message bodies.
     *
     * @param  mixed  $notifications  Notifications meta.
     * @return array{count: int, active: int, names: string[]}
     */
    public static function notification_summary($notifications)
    {
        // Gravity Forms stores and passes notifications as a JSON string.
        if (is_string($notifications)) {
            $decoded = json_decode($notifications, true);
            $notifications = is_array($decoded) ? $decoded : [];
        }
        $count = 0;
        $active = 0;
        $names = [];
        foreach (is_array($notifications) ? $notifications : [] as $notification) {
            if (! is_array($notification)) {
                continue;
            }
            $count++;
            if (! isset($notification['isActive']) || ! empty($notification['isActive'])) {
                $active++;
            }
            if (isset($notification['name']) && count($names) < 20) {
                $names[] = Rollcall_Collector::truncate(wp_strip_all_tags((string) $notification['name']), 80);
            }
        }

        return [
            'count' => $count,
            'active' => $active,
            'names' => $names,
        ];
    }

    /**
     * Reads the title before Gravity Forms deletes the form.
     *
     * @param  int  $form_id  Form ID.
     */
    public static function remember_title($form_id)
    {
        self::$titles[(int) $form_id] = self::title((int) $form_id);
    }

    /**
     * gf.form_deleted.
     *
     * @param  int  $form_id  Form ID.
     */
    public static function on_after_delete_form($form_id)
    {
        $form_id = (int) $form_id;
        self::record_form('gf.form_deleted', $form_id, isset(self::$titles[$form_id]) ? self::$titles[$form_id] : '', ['action' => 'deleted']);
    }

    /**
     * gf.form_deleted with action "trashed" (the form can still be restored).
     *
     * @param  int  $form_id  Form ID.
     */
    public static function on_trashed($form_id)
    {
        self::record_form('gf.form_deleted', (int) $form_id, self::title((int) $form_id), ['action' => 'trashed']);
    }

    /**
     * gf.form_restored (addition).
     *
     * @param  int  $form_id  Form ID.
     */
    public static function on_restored($form_id)
    {
        self::record_form('gf.form_restored', (int) $form_id, self::title((int) $form_id), []);
    }

    /**
     * gf.entries_exported. Fires once, when an export finishes.
     *
     * @param  array  $form  Form.
     * @param  string  $start_date  Start date filter.
     * @param  string  $end_date  End date filter.
     * @param  array|string  $fields  Exported field IDs.
     * @param  string  $export_id  Export ID.
     */
    public static function on_export($form, $start_date = '', $end_date = '', $fields = [], $export_id = '')
    {
        $form_id = is_array($form) && isset($form['id']) ? (int) $form['id'] : 0;
        self::record_form(
            'gf.entries_exported',
            $form_id,
            is_array($form) && isset($form['title']) ? (string) $form['title'] : '',
            [
                'start_date' => (string) $start_date === '' ? null : Rollcall_Collector::truncate((string) $start_date, 20),
                'end_date' => (string) $end_date === '' ? null : Rollcall_Collector::truncate((string) $end_date, 20),
                'field_count' => is_array($fields) ? count($fields) : count(array_filter(explode(',', (string) $fields))),
                'export_id' => Rollcall_Collector::truncate((string) $export_id, 64),
            ]
        );
    }

    /**
     * gf.form_saved, once per form per request.
     *
     * @param  int  $form_id  Form ID.
     * @param  string  $title  Title if known.
     * @param  bool  $is_new  Whether the form is new.
     */
    private static function record_saved($form_id, $title, $is_new)
    {
        if ($form_id <= 0 || isset(self::$saved[$form_id])) {
            return;
        }
        self::$saved[$form_id] = true;
        self::record_form('gf.form_saved', $form_id, $title !== '' ? $title : self::title($form_id), ['new' => $is_new]);
    }

    /**
     * Records a form event.
     *
     * @param  string  $name  Event name.
     * @param  int  $form_id  Form ID.
     * @param  string  $title  Form title.
     * @param  array  $meta  Meta.
     */
    private static function record_form($name, $form_id, $title, array $meta)
    {
        if ($form_id <= 0) {
            return;
        }
        Rollcall_Collector::record(
            $name,
            'integration',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => 'gf_form',
                'object_id' => $form_id,
                'object_label' => $title === '' ? null : $title,
                'meta' => $meta,
            ]
        );
    }

    /**
     * Form title, or '' when it cannot be read.
     *
     * @param  int  $form_id  Form ID.
     * @return string
     */
    private static function title($form_id)
    {
        if ($form_id <= 0 || ! class_exists('GFAPI')) {
            return '';
        }
        $form = GFAPI::get_form($form_id);

        return is_array($form) && isset($form['title']) ? (string) $form['title'] : '';
    }
}
