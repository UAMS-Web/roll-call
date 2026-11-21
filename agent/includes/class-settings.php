<?php

/**
 * Configuration and the settings screen: status rows plus one small form
 * for event class toggles (DECISIONS.md 122).
 *
 * Hub credentials come only from wp-config.php constants, never from the
 * options table, because site administrators on a multisite can read options.
 * The toggles hold no secrets, so they live in a network option.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Settings.
 */
class Rollcall_Settings
{
    /**
     * Network option that lists the switched-off event classes.
     */
    const CLASSES_OPTION = 'rollcall_disabled_classes';

    /**
     * Action name for the toggle form (network_admin_edit_ or admin_post_).
     */
    const CLASSES_ACTION = 'rollcall_classes';

    /**
     * Event classes a network administrator may switch off.
     *
     * @var string[]
     */
    const TOGGLEABLE_CLASSES = ['content', 'platform', 'integration'];

    /**
     * Event classes that are always on: they are the audit record (SPEC 1 goal 3).
     *
     * @var string[]
     */
    const LOCKED_CLASSES = ['authentication', 'identity'];

    /**
     * Event recorded when the stored toggles change. It is collected even while
     * the platform class is off (DECISIONS.md 160).
     */
    const CLASSES_EVENT = 'rollcall.classes_changed';

    /**
     * Switched-off classes, read once per request.
     *
     * @var string[]|null
     */
    private static $disabled_classes = null;

    /**
     * Stored toggles captured just before the option is deleted.
     *
     * @var mixed
     */
    private static $deleting_classes = null;

    /**
     * Registers the admin screen, the toggle form handler, and the login notice.
     */
    public static function init()
    {
        add_filter('login_message', [__CLASS__, 'login_message']);
        if (is_multisite()) {
            add_action('network_admin_menu', [__CLASS__, 'network_menu']);
            add_action('network_admin_edit_'.self::CLASSES_ACTION, [__CLASS__, 'save_classes']);
        } else {
            add_action('admin_menu', [__CLASS__, 'site_menu']);
            add_action('admin_post_'.self::CLASSES_ACTION, [__CLASS__, 'save_classes']);
        }
        self::register_option_hooks(is_multisite());
    }

    /**
     * Watches the toggle option itself, so a change from the form, from WP-CLI
     * (`wp site option update`), or from code is recorded once. On a multisite
     * the network option hooks fire. On a single site update_site_option() calls
     * update_option() and then fires both the option and the network option
     * hooks, so only the option hooks are used there, which also catch a plain
     * update_option() call.
     *
     * @param  bool  $multisite  Whether this is a multisite.
     */
    public static function register_option_hooks($multisite)
    {
        $option = self::CLASSES_OPTION;
        if ($multisite) {
            add_action("add_site_option_{$option}", [__CLASS__, 'on_classes_added'], 10, 2);
            add_action("update_site_option_{$option}", [__CLASS__, 'on_classes_updated_network'], 10, 3);
            add_action("pre_delete_site_option_{$option}", [__CLASS__, 'before_classes_deleted'], 10, 1);
            add_action("delete_site_option_{$option}", [__CLASS__, 'on_classes_deleted'], 10, 0);
        } else {
            add_action("add_option_{$option}", [__CLASS__, 'on_classes_added'], 10, 2);
            add_action("update_option_{$option}", [__CLASS__, 'on_classes_updated_site'], 10, 2);
            add_action('delete_option', [__CLASS__, 'before_classes_deleted'], 10, 1);
            add_action("delete_option_{$option}", [__CLASS__, 'on_classes_deleted'], 10, 0);
        }
    }

    /**
     * Hub URL from the constant, without a trailing slash, or an empty string.
     *
     * @return string
     */
    public static function hub_url()
    {
        if (! defined('ROLLCALL_HUB_URL') || ! is_string(ROLLCALL_HUB_URL)) {
            return '';
        }

        return untrailingslashit(trim(ROLLCALL_HUB_URL));
    }

    /**
     * Install key from the constant, or an empty string.
     *
     * @return string
     */
    public static function install_key()
    {
        if (! defined('ROLLCALL_INSTALL_KEY') || ! is_string(ROLLCALL_INSTALL_KEY)) {
            return '';
        }

        return trim(ROLLCALL_INSTALL_KEY);
    }

    /**
     * Install ID: the part of a key before the first dot.
     *
     * @param  string  $key  Install key.
     * @return string Empty when the key is malformed.
     */
    public static function parse_install_id($key)
    {
        $pos = strpos((string) $key, '.');
        if ($pos === false || $pos === 0 || strlen($key) - 1 === $pos) {
            return '';
        }
        $id = substr($key, 0, $pos);

        return preg_match('/^[0-9a-z]{10,40}$/', $id) ? $id : '';
    }

    /**
     * Install ID for the configured key.
     *
     * @return string
     */
    public static function install_id()
    {
        return self::parse_install_id(self::install_key());
    }

    /**
     * Host of the hub URL.
     *
     * @return string
     */
    public static function hub_host()
    {
        $host = wp_parse_url(self::hub_url(), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    /**
     * Whether the hub host is a local development host (.test).
     *
     * @return bool
     */
    public static function is_dev_host()
    {
        return substr(self::hub_host(), -5) === '.test';
    }

    /**
     * Why the configuration cannot be used, or an empty string when it can.
     *
     * @return string
     */
    public static function config_problem()
    {
        $url = self::hub_url();
        if ($url === '') {
            return 'ROLLCALL_HUB_URL is not defined in wp-config.php.';
        }
        if (self::install_key() === '') {
            return 'ROLLCALL_INSTALL_KEY is not defined in wp-config.php.';
        }
        if (self::install_id() === '') {
            return 'ROLLCALL_INSTALL_KEY is not in the form <install-id>.<secret>.';
        }
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);
        if (self::hub_host() === '') {
            return 'ROLLCALL_HUB_URL has no host.';
        }
        if ($scheme !== 'https' && ! self::is_dev_host()) {
            return 'ROLLCALL_HUB_URL must use https.';
        }

        return '';
    }

    /**
     * Whether the agent is configured and usable.
     *
     * @return bool
     */
    public static function is_configured()
    {
        return self::config_problem() === '';
    }

    /**
     * Hub-issued email salt, or an empty string before the first health ping.
     *
     * @return string
     */
    public static function email_salt()
    {
        $salt = get_site_option('rollcall_email_salt', '');

        return is_string($salt) ? $salt : '';
    }

    /**
     * Keeps only classes that may be switched off, once each, in a fixed order.
     * Authentication, identity, and unknown names are dropped, so they can never
     * be stored as disabled.
     *
     * @param  mixed  $value  Stored or submitted value.
     * @return string[]
     */
    public static function sanitize_disabled_classes($value)
    {
        $value = is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];

        return array_values(array_intersect(self::TOGGLEABLE_CLASSES, $value));
    }

    /**
     * Switched-off event classes. Read once per request; the stored value is
     * sanitized again on read, so a hand-edited option cannot switch off
     * authentication or identity.
     *
     * @return string[]
     */
    public static function disabled_classes()
    {
        if (self::$disabled_classes === null) {
            self::$disabled_classes = self::sanitize_disabled_classes(get_site_option(self::CLASSES_OPTION, []));
        }

        return self::$disabled_classes;
    }

    /**
     * Whether the stored setting lets events of this class be recorded. The
     * rollcall_collect_event filter still has the final say (see the collector).
     *
     * @param  string  $event_class  Event class.
     * @return bool
     */
    public static function class_enabled($event_class)
    {
        return ! in_array((string) $event_class, self::disabled_classes(), true);
    }

    /**
     * Forgets the per-request copy of the toggles (after a save, and in tests).
     */
    public static function reset_classes_cache()
    {
        self::$disabled_classes = null;
    }

    /**
     * add_site_option_{option} (multisite) or add_option_{option} (single site).
     *
     * @param  string  $option  Option name.
     * @param  mixed  $value  Stored value.
     */
    public static function on_classes_added($option, $value)
    {
        self::classes_changed([], $value);
    }

    /**
     * update_site_option_{option}: core passes the new value before the old one.
     *
     * @param  string  $option  Option name.
     * @param  mixed  $value  New value.
     * @param  mixed  $old_value  Old value.
     */
    public static function on_classes_updated_network($option, $value, $old_value)
    {
        self::classes_changed($old_value, $value);
    }

    /**
     * update_option_{option} on a single site: core passes the old value first.
     *
     * @param  mixed  $old_value  Old value.
     * @param  mixed  $value  New value.
     */
    public static function on_classes_updated_site($old_value, $value)
    {
        self::classes_changed($old_value, $value);
    }

    /**
     * Captures the stored toggles before a delete. On a single site this is the
     * generic delete_option action, so other option names return at once.
     *
     * @param  string  $option  Option name.
     */
    public static function before_classes_deleted($option)
    {
        if ($option === self::CLASSES_OPTION) {
            self::$deleting_classes = get_site_option(self::CLASSES_OPTION, []);
        }
    }

    /**
     * After a delete every class is on again.
     */
    public static function on_classes_deleted()
    {
        $old = self::$deleting_classes;
        self::$deleting_classes = null;
        self::classes_changed($old, []);
    }

    /**
     * Records rollcall.classes_changed when the switched-off classes actually
     * differ. Both sides are sanitized the way they are read, so a hand edit that
     * only adds a locked or unknown class changes nothing and records nothing.
     * The acting user is the event's user, as for other platform events.
     *
     * @param  mixed  $old  Old stored value.
     * @param  mixed  $new  New stored value.
     * @return bool Whether an event was queued.
     */
    public static function classes_changed($old, $new)
    {
        self::reset_classes_cache();
        $from = self::sanitize_disabled_classes($old);
        $to = self::sanitize_disabled_classes($new);
        sort($from);
        sort($to);
        if ($from === $to) {
            return false;
        }

        return Rollcall_Collector::record(
            self::CLASSES_EVENT,
            'platform',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => 'option',
                'object_id' => self::CLASSES_OPTION,
                'object_label' => 'Roll Call event classes',
                'meta' => [
                    'from' => $from,
                    'to' => $to,
                ],
            ]
        );
    }

    /**
     * Adds the logging notice to the login screen.
     *
     * @param  string  $message  Existing message.
     * @return string
     */
    public static function login_message($message)
    {
        $notice = '<p class="message rollcall-notice">'.esc_html__('Access to this system is logged.', 'uamswp-roll-call').'</p>';

        return $message.$notice;
    }

    /**
     * Network Admin > Settings > Roll Call.
     */
    public static function network_menu()
    {
        add_submenu_page('settings.php', 'Roll Call', 'Roll Call', 'manage_network_options', 'rollcall', [__CLASS__, 'render']);
    }

    /**
     * Settings > Roll Call on a single site.
     */
    public static function site_menu()
    {
        add_options_page('Roll Call', 'Roll Call', 'manage_options', 'rollcall', [__CLASS__, 'render']);
    }

    /**
     * Status rows shared by the screen and `wp roll-call status`.
     *
     * @return array<string, string>
     */
    public static function status_rows()
    {
        $problem = self::config_problem();
        $oldest = Rollcall_Queue::oldest();
        $backoff = (int) get_site_option('rollcall_backoff_until', 0);
        $last_err = (string) get_site_option('rollcall_last_error', '');

        $off = self::disabled_classes();

        return [
            'Configured' => $problem === '' ? 'yes' : 'no ('.$problem.')',
            'Hub host' => self::hub_host() !== '' ? self::hub_host() : '-',
            'Install ID' => self::install_id() !== '' ? self::install_id() : '-',
            'Agent version' => ROLLCALL_AGENT_VERSION,
            'Queue depth' => (string) Rollcall_Queue::depth(),
            'Oldest queued' => $oldest ? $oldest.' UTC' : '-',
            'Dropped by cap' => (string) (int) get_site_option('rollcall_dropped', 0),
            'Sequence events' => (string) (int) get_site_option('rollcall_seq_events', 0),
            'Sequence sessions' => (string) (int) get_site_option('rollcall_seq_sessions', 0),
            'Sequence health' => (string) (int) get_site_option('rollcall_seq_health', 0),
            'Sequence accounts' => (string) (int) get_site_option('rollcall_seq_accounts', 0),
            'Backoff until' => $backoff > time() ? gmdate('Y-m-d H:i:s', $backoff).' UTC' : 'none',
            'Last ship' => self::format_time((int) get_site_option('rollcall_last_ship', 0)),
            'Last census' => self::format_time((int) get_site_option('rollcall_last_census', 0)),
            'Last health ping' => self::format_time((int) get_site_option('rollcall_last_health', 0)),
            'Last roster' => self::format_time((int) get_site_option('rollcall_last_roster', 0)).(get_site_option('rollcall_last_roster', 0) ? ' ('.(int) get_site_option('rollcall_last_roster_count', 0).' accounts)' : ''),
            'Block list' => (class_exists('Rollcall_Blocklist') ? count(Rollcall_Blocklist::entries()).' entries'.(Rollcall_Blocklist::version() !== '' ? ' (version '.substr(Rollcall_Blocklist::version(), 0, 8).')' : ' (not received yet)') : 'not loaded'),
            'Last error' => $last_err !== '' ? $last_err : 'none',
            'Email salt known' => self::email_salt() !== '' ? 'yes' : 'no',
            'Event classes off' => $off !== [] ? implode(', ', $off) : 'none',
        ];
    }

    /**
     * Formats a Unix time for status output.
     *
     * @param  int  $time  Unix time.
     * @return string
     */
    private static function format_time($time)
    {
        return $time > 0 ? gmdate('Y-m-d H:i:s', $time).' UTC' : 'never';
    }

    /**
     * Capability that may see the screen and change the toggles.
     *
     * @return string
     */
    private static function capability()
    {
        return is_multisite() ? 'manage_network_options' : 'manage_options';
    }

    /**
     * URL of the settings screen.
     *
     * @return string
     */
    private static function screen_url()
    {
        return is_multisite() ? network_admin_url('settings.php?page=rollcall') : admin_url('options-general.php?page=rollcall');
    }

    /**
     * Saves the toggle form. Hooked to network_admin_edit_rollcall_classes on a
     * multisite and admin_post_rollcall_classes on a single site. The form sends
     * the classes left on; everything else that may be switched off is stored as off.
     */
    public static function save_classes()
    {
        if (! current_user_can(self::capability())) {
            wp_die(esc_html__('You are not allowed to change Roll Call settings.', 'uamswp-roll-call'), '', ['response' => 403]);
        }
        check_admin_referer(self::CLASSES_ACTION);

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the allow list below.
        $on = isset($_POST['rollcall_enabled_classes']) ? (array) wp_unslash($_POST['rollcall_enabled_classes']) : [];
        $on = array_map('sanitize_key', array_filter($on, 'is_scalar'));

        self::store_classes($on);

        wp_safe_redirect(add_query_arg('rollcall-saved', '1', self::screen_url()));
        exit;
    }

    /**
     * Stores the form's answer. The option hooks above record the change, so the
     * form itself records nothing and a save is never recorded twice; an
     * unchanged save does not reach the hooks at all.
     *
     * @param  string[]  $on  Classes the form left on.
     */
    public static function store_classes(array $on)
    {
        update_site_option(self::CLASSES_OPTION, self::sanitize_disabled_classes(array_diff(self::TOGGLEABLE_CLASSES, $on)));
        self::reset_classes_cache();
    }

    /**
     * Renders the screen: status rows and the event class form. It never prints
     * the install key, and it has no fields for hub credentials.
     */
    public static function render()
    {
        if (! current_user_can(self::capability())) {
            return;
        }
        $action = is_multisite() ? network_admin_url('edit.php?action='.self::CLASSES_ACTION) : admin_url('admin-post.php');
        $labels = [
            'authentication' => __('Authentication (logins, logouts, passwords, application passwords)', 'uamswp-roll-call'),
            'identity' => __('Identity (accounts, roles, site membership, super admins)', 'uamswp-roll-call'),
            'content' => __('Content (posts, pages, media, terms, menus)', 'uamswp-roll-call'),
            'platform' => __('Platform (plugins, themes, core updates, file edits, watched options)', 'uamswp-roll-call'),
            'integration' => __('Integrations (Gravity Forms, UAMSWP MCP, Form Marshal)', 'uamswp-roll-call'),
        ];

        echo '<div class="wrap"><h1>'.esc_html__('Roll Call', 'uamswp-roll-call').'</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if (isset($_GET['rollcall-saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'.esc_html__('Event classes saved.', 'uamswp-roll-call').'</p></div>';
        }
        echo '<p>'.esc_html__('The hub URL and install key are set as constants in wp-config.php and are not shown or changed here.', 'uamswp-roll-call').'</p>';
        echo '<table class="widefat striped" style="max-width:720px"><tbody>';
        foreach (self::status_rows() as $label => $value) {
            echo '<tr><th scope="row">'.esc_html($label).'</th><td>'.esc_html($value).'</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>'.esc_html__('Event classes', 'uamswp-roll-call').'</h2>';
        echo '<form method="post" action="'.esc_url($action).'">';
        wp_nonce_field(self::CLASSES_ACTION);
        if (! is_multisite()) {
            echo '<input type="hidden" name="action" value="'.esc_attr(self::CLASSES_ACTION).'">';
        }
        echo '<fieldset><legend class="screen-reader-text">'.esc_html__('Event classes', 'uamswp-roll-call').'</legend>';
        foreach (self::LOCKED_CLASSES as $class) {
            echo '<p><label><input type="checkbox" checked disabled> '.esc_html($labels[$class]).' <em>'.esc_html__('(always on)', 'uamswp-roll-call').'</em></label></p>';
        }
        foreach (self::TOGGLEABLE_CLASSES as $class) {
            echo '<p><label><input type="checkbox" name="rollcall_enabled_classes[]" value="'.esc_attr($class).'"'.checked(self::class_enabled($class), true, false).'> '.esc_html($labels[$class]).'</label></p>';
        }
        echo '</fieldset>';
        echo '<p class="description">'.esc_html__('Events in a class that is off are not recorded at all. Authentication and identity events are the audit record and cannot be switched off.', 'uamswp-roll-call').'</p>';
        submit_button(__('Save event classes', 'uamswp-roll-call'));
        echo '</form></div>';
    }
}
