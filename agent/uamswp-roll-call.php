<?php

/**
 * Plugin Name:       UAMSWP Roll Call
 * Description:       Records authentication, identity, content, and platform events and ships them to the Roll Call hub. Observes only; changes no session state.
 * Version:           0.8.2
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Network:           true
 * Author:            UAMS Web Services
 * Text Domain:       uamswp-roll-call
 */
if (! defined('ABSPATH')) {
    exit;
}

define('ROLLCALL_AGENT_VERSION', '0.8.2');
define('ROLLCALL_DB_VERSION', '1');
define('ROLLCALL_PLUGIN_FILE', __FILE__);
define('ROLLCALL_PLUGIN_DIR', plugin_dir_path(__FILE__));

require_once ROLLCALL_PLUGIN_DIR.'includes/class-settings.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-queue.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-collector.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-census.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-content.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-platform.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-roster.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-shipper.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-blocklist.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/class-policy.php';
require_once ROLLCALL_PLUGIN_DIR.'includes/integrations/uamswp-mcp.php';

if (defined('WP_CLI') && WP_CLI) {
    require_once ROLLCALL_PLUGIN_DIR.'includes/class-cli.php';
    WP_CLI::add_command('roll-call', 'Rollcall_CLI');
}

/**
 * Cron hook names, and the schedule each one uses.
 *
 * @return array<string, string>
 */
function rollcall_cron_hooks()
{
    return [
        'rollcall_cron_ship' => 'rollcall_minute',
        'rollcall_cron_census' => 'rollcall_five_minutes',
        'rollcall_cron_health' => 'rollcall_five_minutes',
        'rollcall_cron_roster' => 'daily',
    ];
}

/**
 * Adds the one-minute and five-minute schedules.
 *
 * @param  array  $schedules  Existing schedules.
 * @return array
 */
function rollcall_cron_schedules($schedules)
{
    $schedules['rollcall_minute'] = [
        'interval' => 60,
        'display' => __('Every minute (Roll Call)', 'uamswp-roll-call'),
    ];
    $schedules['rollcall_five_minutes'] = [
        'interval' => 300,
        'display' => __('Every five minutes (Roll Call)', 'uamswp-roll-call'),
    ];

    return $schedules;
}
add_filter('cron_schedules', 'rollcall_cron_schedules');

/**
 * Schedules the cron events on the current site if they are missing.
 * Callers make sure the current site is the main site.
 */
function rollcall_schedule_cron()
{
    foreach (rollcall_cron_hooks() as $hook => $recurrence) {
        if (! wp_next_scheduled($hook)) {
            wp_schedule_event(time() + 30, $recurrence, $hook);
        }
    }
}

/**
 * Removes the cron events from the current site.
 */
function rollcall_unschedule_cron()
{
    foreach (array_keys(rollcall_cron_hooks()) as $hook) {
        wp_clear_scheduled_hook($hook);
    }
}

/**
 * Runs a callback in the context of the main site, then switches back.
 *
 * @param  callable  $callback  Callback.
 */
function rollcall_on_main_site($callback)
{
    $switched = false;
    if (is_multisite() && ! is_main_site()) {
        switch_to_blog(get_main_site_id());
        $switched = true;
    }
    call_user_func($callback);
    if ($switched) {
        restore_current_blog();
    }
}

/**
 * Activation. On a multisite the plugin must be network-activated, because
 * the queue and the census are per install, not per subsite.
 *
 * @param  bool  $network_wide  Whether this is a network activation.
 */
function rollcall_activate($network_wide)
{
    if (is_multisite() && ! $network_wide) {
        wp_die(
            esc_html__('UAMSWP Roll Call must be network-activated on a multisite.', 'uamswp-roll-call'),
            esc_html__('Network activation required', 'uamswp-roll-call'),
            ['back_link' => true]
        );
    }
    Rollcall_Queue::install();
    rollcall_on_main_site(
        function () {
            // cron_schedules is already filtered, so the custom recurrences exist here.
            rollcall_schedule_cron();
        }
    );
}
register_activation_hook(__FILE__, 'rollcall_activate');

/**
 * Deactivation clears the cron events. The queue table is left in place.
 */
function rollcall_deactivate()
{
    rollcall_on_main_site('rollcall_unschedule_cron');
}
register_deactivation_hook(__FILE__, 'rollcall_deactivate');

/**
 * Admin-only self-repair: creates the table after an upgrade and restores
 * missing cron events. Runs on the main site only, never on the front end.
 */
function rollcall_admin_maintenance()
{
    if (get_site_option('rollcall_db_version') !== ROLLCALL_DB_VERSION) {
        Rollcall_Queue::install();
    }
    if (is_main_site()) {
        rollcall_schedule_cron();
    }
}
add_action('admin_init', 'rollcall_admin_maintenance');

Rollcall_Settings::init();
Rollcall_Collector::init();
Rollcall_Census::init();
Rollcall_Content::init();
Rollcall_Platform::init();
Rollcall_Shipper::init();
Rollcall_Blocklist::init();

/**
 * Loads an integration only when its plugin is active on this site. UAMSWP MCP
 * forwarding is table-driven and always loaded: it does nothing where no MCP
 * audit table exists.
 */
function rollcall_load_integrations()
{
    if (class_exists('GFForms')) {
        require_once ROLLCALL_PLUGIN_DIR.'includes/integrations/gravity-forms.php';
        Rollcall_Gravity_Forms::init();
    }
    if (defined('FMARSHAL_VERSION')) {
        require_once ROLLCALL_PLUGIN_DIR.'includes/integrations/form-marshal.php';
        Rollcall_Form_Marshal::init();
    }
    if (class_exists('user_switching')) {
        require_once ROLLCALL_PLUGIN_DIR.'includes/integrations/user-switching.php';
        Rollcall_User_Switching::init();
    }
}
add_action('plugins_loaded', 'rollcall_load_integrations', 20);
