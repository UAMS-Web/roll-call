<?php

/**
 * Form Marshal events (class integration). Loaded only when Form Marshal is active.
 *
 * Form Marshal reports every enforcement change through one action,
 * form_marshal/event ( $action, $data ). Confirmed against Form Marshal 0.3.1.
 * Form IDs, exception IDs, reasons, and form titles only; never exception
 * notes, intended-use text, or requesters' details.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Form Marshal integration.
 */
class Rollcall_Form_Marshal
{
    /**
     * Form Marshal action => Roll Call event. Actions not listed pass through as
     * form_marshal.<action>; warnings are skipped.
     *
     * @var array<string, string|null>
     */
    const EVENTS = [
        'block' => 'form_marshal.blocked',
        'unblock' => 'form_marshal.unblocked',
        'exception_approve' => 'form_marshal.exception_granted',
        'exception_request' => 'form_marshal.exception_requested',
        'exception_deny' => 'form_marshal.exception_denied',
        'exception_revoke' => 'form_marshal.exception_revoked',
        'exception_refer' => 'form_marshal.exception_referred',
        'exception_expire' => 'form_marshal.exception_expired',
        'exception_expiring' => null,
        'form_request' => 'form_marshal.form_requested',
    ];

    /**
     * Registers the hook.
     */
    public static function init()
    {
        add_action('form_marshal/event', [__CLASS__, 'on_event'], 10, 2);
    }

    /**
     * Maps a Form Marshal action to an event name, or null to skip it.
     *
     * @param  string  $action  Form Marshal action.
     * @return string|null
     */
    public static function event_name($action)
    {
        $action = strtolower(preg_replace('/[^a-z0-9_]/i', '', (string) $action));
        if ($action === '') {
            return null;
        }
        if (array_key_exists($action, self::EVENTS)) {
            return self::EVENTS[$action];
        }

        return substr('form_marshal.'.$action, 0, 64);
    }

    /**
     * One event per Form Marshal action.
     *
     * @param  string  $action  Action.
     * @param  array  $data  Data: form_id, reason, exception_id, expires_at, title.
     */
    public static function on_event($action, $data = [])
    {
        $name = self::event_name($action);
        if ($name === null) {
            return;
        }
        $data = is_array($data) ? $data : [];
        $form_id = isset($data['form_id']) ? (int) $data['form_id'] : 0;
        $meta = [];
        if (isset($data['reason']) && (string) $data['reason'] !== '') {
            $meta['reason'] = Rollcall_Collector::truncate(sanitize_key((string) $data['reason']), 60);
        }
        if (isset($data['exception_id'])) {
            $meta['exception_id'] = (int) $data['exception_id'];
        }
        if (isset($data['expires_at'])) {
            $meta['expires_at'] = Rollcall_Collector::truncate((string) $data['expires_at'], 20);
        }

        $label = '';
        if ($form_id > 0 && class_exists('GFAPI')) {
            $form = GFAPI::get_form($form_id);
            $label = is_array($form) && isset($form['title']) ? (string) $form['title'] : '';
        } elseif (isset($data['title'])) {
            // A requested form that does not exist yet: its proposed title.
            $label = (string) $data['title'];
        }

        Rollcall_Collector::record(
            $name,
            'integration',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => 'gf_form',
                'object_id' => $form_id > 0 ? $form_id : null,
                'object_label' => $label === '' ? null : $label,
                'meta' => $meta,
            ]
        );
    }
}
