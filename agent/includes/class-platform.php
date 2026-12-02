<?php

/**
 * Platform events: plugins, themes, core, file edits, watched options, and
 * cron requests that bypass the system cron. Values of secret-bearing
 * options are never read into an event.
 *
 * Hook list with file and line in core: docs/event-catalog.md.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Platform collector.
 */
class Rollcall_Platform
{
    /**
     * Options whose old and new values are sent (non-sensitive scalars).
     *
     * @var string[]
     */
    const VALUE_OPTIONS = ['siteurl', 'home', 'users_can_register', 'default_role', 'options_google_tag_manager_id', 'options_google_tag_manager_disable'];

    /**
     * The uams-2020 theme's site identity options (its ACF options page, read
     * in wp-content/themes/uams-2020/functions.php). An explicit list, not a
     * prefix, so a new option under the same prefix is not sent without review.
     * Scalar values are sent; arrays are reported by name only.
     *
     * @var string[]
     */
    const IDENTITY_OPTIONS = [
        'options_uamswp_template',
        'options_uamswp_location',
        'options_uamswp_institute',
        'options_uamswp_regional_campus',
        'options_uamswp_uams_subsite',
        'options_uamswp_uamshealth_subsite',
        'options_uamswp_inside_subsite',
        'options_uamswp_institute_aging_dept',
        'options_uamswp_institute_eye_dept',
        'options_uamswp_institute_spine_dept',
        'options_uamswp_institute_digi-health_dept',
        'options_uamswp_institute_pri_dept',
        'options_uamswp_institute_tri_dept',
        'options_uamswp_institute_cancer_dept',
        'options_uamswp_institute_ichi_dept',
        'options_uamswp_uams_cohp_dept',
        'options_uamswp_uams_com_dept',
        'options_uamswp_uams_con_dept',
        'options_uamswp_uams_cop_dept',
        'options_uamswp_uams_coph_dept',
        'options_uamswp_uams_grad-school_dept',
        'options_uamswp_uams_other_dept',
    ];

    /**
     * Options reported by name only. Gravity Forms settings can hold a
     * license key, reCAPTCHA secrets, and the site secret.
     *
     * @var string[]
     */
    const NAME_ONLY_OPTIONS = [
        'rg_gforms_key',
        'rg_gforms_license',
        'rg_gforms_captcha_public_key',
        'rg_gforms_captcha_private_key',
        'rg_gforms_captcha_type',
        'rg_gforms_currency',
        'rg_gforms_default_theme',
        'rg_gforms_disable_css',
        'rg_gforms_enable_akismet',
        'gform_enable_logging',
        'gform_enable_noconflict',
        'gform_enable_background_updates',
        'gform_enable_toolbar_menu',
        'gform_enable_dashboard_widget',
        'gform_enable_async_notifications',
        'gravityformsaddon_gravityformswebapi_settings',
        'gf_site_key',
        'gf_site_secret',
    ];

    /**
     * Plugins whose activation or deactivation this request announced with
     * the non-silent activate_plugin / deactivate_plugin actions. Their
     * active_plugins change is already a plugin event.
     *
     * @var array<string, bool>
     */
    private static $announced = [];

    /**
     * Plugin names captured on delete_plugin, before the files are gone.
     *
     * @var array<string, string>
     */
    private static $deleting = [];

    /**
     * File being edited in the theme or plugin editor, with its hash.
     *
     * @var array|null
     */
    private static $editing = null;

    /**
     * Options whose scalar values are sent, keyed by name: VALUE_OPTIONS and
     * IDENTITY_OPTIONS after the rollcall_watched_options filter. Built once
     * per request.
     *
     * @var array<string, bool>|null
     */
    private static $value_options = null;

    /**
     * Registers hooks.
     */
    public static function init()
    {
        add_action('activate_plugin', [__CLASS__, 'announce_plugin'], 10, 1);
        add_action('deactivate_plugin', [__CLASS__, 'announce_plugin'], 10, 1);
        add_action('activated_plugin', [__CLASS__, 'on_activated_plugin'], 10, 2);
        add_action('deactivated_plugin', [__CLASS__, 'on_deactivated_plugin'], 10, 2);
        add_action('delete_plugin', [__CLASS__, 'on_delete_plugin'], 10, 1);
        add_action('deleted_plugin', [__CLASS__, 'on_deleted_plugin'], 10, 2);
        add_action('upgrader_process_complete', [__CLASS__, 'on_upgrader_complete'], 10, 2);
        add_action('switch_theme', [__CLASS__, 'on_switch_theme'], 10, 3);
        add_action('_core_updated_successfully', [__CLASS__, 'on_core_updated'], 10, 1);
        add_action('wp_ajax_edit-theme-plugin-file', [__CLASS__, 'before_file_edit'], 1, 0);
        add_action('updated_option', [__CLASS__, 'on_updated_option'], 10, 3);
        add_action('added_option', [__CLASS__, 'on_added_option'], 10, 2);
        add_action('update_site_option_active_sitewide_plugins', [__CLASS__, 'on_sitewide_plugins'], 10, 3);
        add_action('init', [__CLASS__, 'check_cron_request'], 0, 0);
    }

    /* ------------------------------------------------------------------
     * Pure helpers (unit tested in agent/tests/run.php)
     * ------------------------------------------------------------------ */

    /**
     * Whether an option is on the watchlist.
     *
     * @param  string  $option  Option name.
     * @return bool
     */
    public static function is_watched($option)
    {
        $option = (string) $option;

        return isset(self::value_options()[$option])
            || $option === 'admin_email'
            || $option === 'active_plugins'
            || in_array($option, self::NAME_ONLY_OPTIONS, true);
    }

    /**
     * Options whose old and new scalar values are sent. Filter:
     * rollcall_watched_options( string[] $names ) adds names (or removes them).
     * Add only options whose values are safe to send to the hub. admin_email,
     * the plugin lists, and the name-only options keep their own rules even if
     * a filter lists them.
     *
     * @return array<string, bool>
     */
    public static function value_options()
    {
        if (self::$value_options === null) {
            $names = apply_filters('rollcall_watched_options', array_merge(self::VALUE_OPTIONS, self::IDENTITY_OPTIONS));
            $names = is_array($names) ? array_filter($names, 'is_string') : [];
            self::$value_options = array_fill_keys($names, true);
        }

        return self::$value_options;
    }

    /**
     * Forgets the per-request watch list (tests).
     */
    public static function reset_watch_cache()
    {
        self::$value_options = null;
    }

    /**
     * Builds the meta for option.changed, or null when the option is not
     * watched or nothing reportable changed. Values are included only for
     * non-sensitive scalars.
     *
     * @param  string  $option  Option name.
     * @param  mixed  $old  Old value.
     * @param  mixed  $new  New value.
     * @param  string  $salt  Hub-issued email salt.
     * @param  array  $announced  Plugin basenames already reported this request.
     * @return array|null
     */
    public static function option_meta($option, $old, $new, $salt, array $announced = [])
    {
        $option = (string) $option;
        if (! self::is_watched($option)) {
            return null;
        }

        if ($option === 'active_plugins' || $option === 'active_sitewide_plugins') {
            $diff = self::plugin_list_diff($old, $new, $option === 'active_sitewide_plugins');
            foreach (['added', 'removed'] as $side) {
                $diff[$side] = array_values(array_diff($diff[$side], $announced));
            }
            if (! $diff['added'] && ! $diff['removed']) {
                return null;
            }

            return $diff;
        }

        if ($option === 'admin_email') {
            return [
                'old_hash' => Rollcall_Collector::email_hash(is_scalar($old) ? (string) $old : '', $salt),
                'new_hash' => Rollcall_Collector::email_hash(is_scalar($new) ? (string) $new : '', $salt),
            ];
        }

        if (in_array($option, self::NAME_ONLY_OPTIONS, true)) {
            return ['values' => 'withheld'];
        }

        // Value options, site identity options, and names added by the filter.
        if (($old === null || is_scalar($old)) && ($new === null || is_scalar($new))) {
            return [
                'old' => $old === null ? null : Rollcall_Collector::truncate((string) $old, 200),
                'new' => $new === null ? null : Rollcall_Collector::truncate((string) $new, 200),
            ];
        }

        return ['values' => 'not_scalar'];
    }

    /**
     * Added and removed plugin basenames between two active plugin lists.
     * active_plugins is a list of basenames; active_sitewide_plugins maps
     * basename to activation time.
     *
     * @param  mixed  $old  Old value.
     * @param  mixed  $new  New value.
     * @param  bool  $by_keys  Whether basenames are the array keys.
     * @return array{added: string[], removed: string[]}
     */
    public static function plugin_list_diff($old, $new, $by_keys)
    {
        $old = is_array($old) ? ($by_keys ? array_keys($old) : array_values($old)) : [];
        $new = is_array($new) ? ($by_keys ? array_keys($new) : array_values($new)) : [];
        $old = array_map('strval', $old);
        $new = array_map('strval', $new);

        return [
            'added' => array_values(array_diff($new, $old)),
            'removed' => array_values(array_diff($old, $new)),
        ];
    }

    /**
     * Whether a request is an HTTP hit on wp-cron.php while the site says
     * WP-Cron is disabled (so it did not come from WordPress's own spawn,
     * and not from the WP-CLI system cron).
     *
     * @param  bool  $doing_cron  DOING_CRON.
     * @param  bool  $disabled  DISABLE_WP_CRON.
     * @param  bool  $is_cli  WP_CLI.
     * @param  string  $request_uri  REQUEST_URI.
     * @return bool
     */
    public static function is_manual_cron($doing_cron, $disabled, $is_cli, $request_uri)
    {
        return $doing_cron && $disabled && ! $is_cli && strpos((string) $request_uri, 'wp-cron.php') !== false;
    }

    /* ------------------------------------------------------------------
     * Recording
     * ------------------------------------------------------------------ */

    /**
     * Records a platform event with the current user as subject.
     *
     * @param  string  $name  Event name.
     * @param  string  $type  Object type.
     * @param  string|int|null  $id  Object ID.
     * @param  string  $label  Object label.
     * @param  array  $meta  Meta.
     */
    private static function record($name, $type, $id, $label, array $meta = [])
    {
        Rollcall_Collector::record(
            $name,
            'platform',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => $type,
                'object_id' => $id,
                'object_label' => $label,
                'meta' => $meta,
            ]
        );
    }

    /**
     * Plugin name from its header, or the basename. Admin context only.
     *
     * @param  string  $plugin  Plugin basename.
     * @return string
     */
    private static function plugin_name($plugin)
    {
        $plugin = (string) $plugin;
        $path = WP_PLUGIN_DIR.'/'.$plugin;
        if (validate_file($plugin) === 0 && function_exists('get_plugin_data') && is_readable($path)) {
            $data = get_plugin_data($path, false, false);
            if (! empty($data['Name'])) {
                return (string) $data['Name'];
            }
        }

        return $plugin;
    }

    /**
     * Plugin version from its header, or empty.
     *
     * @param  string  $plugin  Plugin basename.
     * @return string
     */
    private static function plugin_version($plugin)
    {
        $path = WP_PLUGIN_DIR.'/'.(string) $plugin;
        if (validate_file((string) $plugin) === 0 && function_exists('get_plugin_data') && is_readable($path)) {
            $data = get_plugin_data($path, false, false);

            return isset($data['Version']) ? (string) $data['Version'] : '';
        }

        return '';
    }

    /* ------------------------------------------------------------------
     * Plugins, themes, core
     * ------------------------------------------------------------------ */

    /**
     * Remembers a plugin announced by a non-silent (de)activation.
     *
     * @param  string  $plugin  Plugin basename.
     */
    public static function announce_plugin($plugin)
    {
        self::$announced[(string) $plugin] = true;
    }

    /**
     * plugin.activated.
     *
     * @param  string  $plugin  Plugin basename.
     * @param  bool  $network_wide  Network activation.
     */
    public static function on_activated_plugin($plugin, $network_wide = false)
    {
        self::record('plugin.activated', 'plugin', (string) $plugin, self::plugin_name($plugin), ['network_wide' => (bool) $network_wide]);
    }

    /**
     * plugin.deactivated.
     *
     * @param  string  $plugin  Plugin basename.
     * @param  bool  $network_wide  Network deactivation.
     */
    public static function on_deactivated_plugin($plugin, $network_wide = false)
    {
        self::record('plugin.deactivated', 'plugin', (string) $plugin, self::plugin_name($plugin), ['network_wide' => (bool) $network_wide]);
    }

    /**
     * Captures the plugin name before its files are deleted.
     *
     * @param  string  $plugin  Plugin basename.
     */
    public static function on_delete_plugin($plugin)
    {
        self::$deleting[(string) $plugin] = self::plugin_name($plugin);
    }

    /**
     * plugin.deleted, only when the deletion succeeded.
     *
     * @param  string  $plugin  Plugin basename.
     * @param  bool  $deleted  Whether the files were deleted.
     */
    public static function on_deleted_plugin($plugin, $deleted)
    {
        $plugin = (string) $plugin;
        $label = isset(self::$deleting[$plugin]) ? self::$deleting[$plugin] : $plugin;
        unset(self::$deleting[$plugin]);
        if (! $deleted) {
            return;
        }
        self::record('plugin.deleted', 'plugin', $plugin, $label);
    }

    /**
     * plugin.installed, plugin.updated, theme.installed, theme.updated.
     * One event per upgrader run; a bulk update lists its items in meta.
     * Core is covered by _core_updated_successfully, translations are skipped.
     *
     * @param  WP_Upgrader  $upgrader  Upgrader.
     * @param  array  $hook_extra  Details.
     */
    public static function on_upgrader_complete($upgrader, $hook_extra)
    {
        $hook_extra = is_array($hook_extra) ? $hook_extra : [];
        $type = isset($hook_extra['type']) ? (string) $hook_extra['type'] : '';
        $action = isset($hook_extra['action']) ? (string) $hook_extra['action'] : 'update';
        if (! in_array($type, ['plugin', 'theme'], true) || ! in_array($action, ['install', 'update'], true)) {
            return;
        }
        if (is_object($upgrader) && isset($upgrader->result) && (is_wp_error($upgrader->result) || $upgrader->result === false)) {
            return;
        }

        $items = [];
        if ($type === 'plugin') {
            if (! empty($hook_extra['plugins']) && is_array($hook_extra['plugins'])) {
                $items = $hook_extra['plugins'];
            } elseif (! empty($hook_extra['plugin'])) {
                $items = [$hook_extra['plugin']];
            } elseif (is_object($upgrader) && method_exists($upgrader, 'plugin_info')) {
                $info = $upgrader->plugin_info();
                $items = $info ? [$info] : [];
            }
        } else {
            if (! empty($hook_extra['themes']) && is_array($hook_extra['themes'])) {
                $items = $hook_extra['themes'];
            } elseif (! empty($hook_extra['theme'])) {
                $items = [$hook_extra['theme']];
            } elseif (is_object($upgrader) && method_exists($upgrader, 'theme_info')) {
                $theme = $upgrader->theme_info();
                $items = ($theme instanceof WP_Theme) ? [$theme->get_stylesheet()] : [];
            }
        }
        $items = array_values(array_slice(array_map('strval', $items), 0, 50));
        if (! $items) {
            return;
        }

        $versions = [];
        foreach (array_slice($items, 0, 20) as $item) {
            if ($type === 'plugin') {
                $versions[$item] = self::plugin_version($item);
            } else {
                $theme = wp_get_theme($item);
                $versions[$item] = $theme->exists() ? (string) $theme->get('Version') : '';
            }
        }

        $name = $type.($action === 'install' ? '.installed' : '.updated');
        $first = $items[0];
        if (count($items) === 1) {
            $label = $type === 'plugin' ? self::plugin_name($first) : (string) wp_get_theme($first)->get('Name');
            self::record($name, $type, $first, $label !== '' ? $label : $first, ['version' => $versions[$first]]);

            return;
        }
        self::record($name, $type, null, count($items).' '.$type.'s', ['items' => $versions]);
    }

    /**
     * theme.switched.
     *
     * @param  string  $new_name  New theme name.
     * @param  WP_Theme  $new_theme  New theme.
     * @param  WP_Theme  $old_theme  Old theme.
     */
    public static function on_switch_theme($new_name, $new_theme = null, $old_theme = null)
    {
        $id = ($new_theme instanceof WP_Theme) ? $new_theme->get_stylesheet() : '';
        $from = ($old_theme instanceof WP_Theme) ? $old_theme->get_stylesheet() : '';
        self::record('theme.switched', 'theme', $id, (string) $new_name, ['from' => $from]);
    }

    /**
     * core.updated.
     *
     * @param  string  $wp_version  New version.
     */
    public static function on_core_updated($wp_version)
    {
        self::record('core.updated', 'core', (string) $wp_version, 'WordPress '.$wp_version, ['version' => (string) $wp_version]);
    }

    /* ------------------------------------------------------------------
     * Theme and plugin file editor
     * ------------------------------------------------------------------ */

    /**
     * Before core's editor AJAX handler runs: resolves the target file and
     * hashes it. The event is decided at shutdown, after core has written
     * the file and possibly rolled it back.
     */
    public static function before_file_edit()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- core verifies the nonce; this only reads which file.
        $file = isset($_POST['file']) ? sanitize_text_field(wp_unslash($_POST['file'])) : '';
        $plugin = isset($_POST['plugin']) ? sanitize_text_field(wp_unslash($_POST['plugin'])) : '';
        $theme = isset($_POST['theme']) ? sanitize_text_field(wp_unslash($_POST['theme'])) : '';
        // phpcs:enable
        if ($file === '' || validate_file($file) !== 0) {
            return;
        }
        // Core checks capability and nonce after this runs; hash nothing for people who cannot edit.
        if (($plugin !== '' && ! current_user_can('edit_plugins')) || ($plugin === '' && ! current_user_can('edit_themes'))) {
            return;
        }
        if ($plugin !== '') {
            $root = WP_PLUGIN_DIR;
            $path = $root.'/'.$file;
            $kind = 'plugin';
            $owner = $plugin;
        } elseif ($theme !== '' && validate_file($theme) === 0) {
            $root = get_theme_root($theme).'/'.$theme;
            $path = $root.'/'.$file;
            $kind = 'theme';
            $owner = $theme;
        } else {
            return;
        }
        $real = realpath($path);
        $base = realpath($root);
        if ($real === false || $base === false || strpos($real, $base.DIRECTORY_SEPARATOR) !== 0 || ! is_file($real) || filesize($real) > 2097152) {
            return;
        }
        self::$editing = [
            'path' => $real,
            'hash' => (string) sha1_file($real),
            'kind' => $kind,
            'owner' => $owner,
            'file' => $file,
        ];
        add_action('shutdown', [__CLASS__, 'after_file_edit'], 0, 0);
    }

    /**
     * file.edited when the file's contents changed and stayed changed.
     */
    public static function after_file_edit()
    {
        if (self::$editing === null) {
            return;
        }
        $edit = self::$editing;
        self::$editing = null;
        clearstatcache(true, $edit['path']);
        $after = is_file($edit['path']) ? (string) sha1_file($edit['path']) : '';
        if ($after === '' || $after === $edit['hash']) {
            return;
        }
        self::record('file.edited', $edit['kind'], $edit['owner'], $edit['file'], ['file' => Rollcall_Collector::truncate($edit['file'], 200)]);
    }

    /* ------------------------------------------------------------------
     * Options and cron
     * ------------------------------------------------------------------ */

    /**
     * option.changed for watched options.
     *
     * @param  string  $option  Option name.
     * @param  mixed  $old  Old value.
     * @param  mixed  $new  New value.
     */
    public static function on_updated_option($option, $old, $new)
    {
        if (! self::is_watched($option)) {
            return;
        }
        self::record_option((string) $option, $old, $new);
    }

    /**
     * option.changed for a watched option set for the first time.
     *
     * @param  string  $option  Option name.
     * @param  mixed  $value  Value.
     */
    public static function on_added_option($option, $value)
    {
        if (! self::is_watched($option)) {
            return;
        }
        self::record_option((string) $option, null, $value);
    }

    /**
     * option.changed for active_sitewide_plugins (network option).
     *
     * @param  string  $option  Option name.
     * @param  mixed  $value  New value.
     * @param  mixed  $old_value  Old value.
     */
    public static function on_sitewide_plugins($option, $value, $old_value)
    {
        $diff = self::plugin_list_diff($old_value, $value, true);
        foreach (['added', 'removed'] as $side) {
            $diff[$side] = array_values(array_diff($diff[$side], array_keys(self::$announced)));
        }
        if (! $diff['added'] && ! $diff['removed']) {
            return;
        }
        $diff['network'] = true;
        self::record('option.changed', 'option', 'active_sitewide_plugins', 'active_sitewide_plugins', $diff);
    }

    /**
     * Builds and records one option.changed event.
     *
     * @param  string  $option  Option name.
     * @param  mixed  $old  Old value.
     * @param  mixed  $new  New value.
     */
    private static function record_option($option, $old, $new)
    {
        $meta = self::option_meta($option, $old, $new, Rollcall_Settings::email_salt(), array_keys(self::$announced));
        if ($meta === null) {
            return;
        }
        self::record('option.changed', 'option', Rollcall_Collector::truncate($option, 64), $option, $meta);
    }

    /**
     * cron.spawned_manually: an HTTP request to wp-cron.php while
     * DISABLE_WP_CRON is set. Constant checks only on other requests.
     */
    public static function check_cron_request()
    {
        if (! defined('DOING_CRON') || ! DOING_CRON) {
            return;
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if (! self::is_manual_cron(true, defined('DISABLE_WP_CRON') && DISABLE_WP_CRON, defined('WP_CLI') && WP_CLI, $uri)) {
            return;
        }
        self::record('cron.spawned_manually', 'cron', null, 'wp-cron.php');
    }
}
