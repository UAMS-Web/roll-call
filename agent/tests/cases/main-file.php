<?php

/**
 * The plugin's main file: what loading it registers, the cron schedules, activation,
 * deactivation, self-repair, and the integrations that load only with their plugin.
 */
define('ROLLCALL_TEST_MAIN_FILE', true);
require __DIR__.'/../wp.php';
require __DIR__.'/../wp-cli.php';
define('WP_CLI', true);

$GLOBALS['scheduled'] = $GLOBALS['switches'] = $GLOBALS['activation'] = [];

function plugin_dir_path($file)
{
    return str_replace(DIRECTORY_SEPARATOR, '/', dirname($file)).'/';
}

function register_activation_hook($file, $callback)
{
    $GLOBALS['activation']['on'] = [$file, $callback];
}

function register_deactivation_hook($file, $callback)
{
    $GLOBALS['activation']['off'] = [$file, $callback];
}

function wp_next_scheduled($hook)
{
    return isset($GLOBALS['scheduled'][$hook]) ? $GLOBALS['scheduled'][$hook][0] : false;
}

function wp_schedule_event($time, $recurrence, $hook)
{
    $GLOBALS['scheduled'][$hook] = [$time, $recurrence, WP::$blog_id];
}

function wp_clear_scheduled_hook($hook)
{
    unset($GLOBALS['scheduled'][$hook]);
    $GLOBALS['switches'][] = "clear {$hook} on ".WP::$blog_id;
}

function switch_to_blog($blog_id)
{
    $GLOBALS['switches'][] = "switch {$blog_id}";
    $GLOBALS['previous_blog'] = WP::$blog_id;
    WP::$blog_id = $blog_id;
}

function restore_current_blog()
{
    $GLOBALS['switches'][] = 'restore';
    WP::$blog_id = $GLOBALS['previous_blog'];
}

function esc_html__($text, $domain = 'default')
{
    return htmlspecialchars($text);
}

function wp_die($message = '', $title = '', $args = [])
{
    $GLOBALS['died'] = [$message, $title, $args];

    throw new RuntimeException('wp_die');
}

require __DIR__.'/../../uamswp-roll-call.php';

$header = file_get_contents(__DIR__.'/../../uamswp-roll-call.php');
preg_match('/^ \* Version:\s+(\S+)/m', $header, $m);
check('the version constant matches the header', $m[1], ROLLCALL_AGENT_VERSION);
check('schema version', '1', ROLLCALL_DB_VERSION);
check('plugin file', 'uamswp-roll-call.php', basename(ROLLCALL_PLUGIN_FILE));
foreach (['Settings', 'Queue', 'Collector', 'Census', 'Content', 'Platform', 'Roster', 'Shipper', 'Blocklist', 'Policy', 'Mcp_Forwarder', 'CLI'] as $class) {
    check("Rollcall_{$class} is loaded", true, class_exists("Rollcall_{$class}", false));
}
check('the command is registered', ['roll-call' => 'Rollcall_CLI'], WP_CLI::$commands);
check('settings, collector, census, content, platform, shipper and block list start', [true, true, true, true, true, true, true], [
    hooked('login_message', ['Rollcall_Settings', 'login_message']),
    hooked('wp_login', ['Rollcall_Collector', 'on_login']),
    hooked('admin_init', ['Rollcall_Census', 'touch_last_seen']),
    hooked('transition_post_status', ['Rollcall_Content', 'on_transition']),
    hooked('activated_plugin', ['Rollcall_Platform', 'on_activated_plugin']),
    hooked('rollcall_cron_ship', ['Rollcall_Shipper', 'cron_ship']),
    hooked('authenticate', ['Rollcall_Blocklist', 'on_authenticate_start'], 1),
]);
check('hooks of its own', [true, true, true], [
    hooked('cron_schedules', 'rollcall_cron_schedules'),
    hooked('admin_init', 'rollcall_admin_maintenance'),
    hooked('plugins_loaded', 'rollcall_load_integrations', 20),
]);
check('activation hooks', [[ROLLCALL_PLUGIN_FILE, 'rollcall_activate'], [ROLLCALL_PLUGIN_FILE, 'rollcall_deactivate']], [$GLOBALS['activation']['on'], $GLOBALS['activation']['off']]);

check('cron hooks and schedules', [
    'rollcall_cron_ship' => 'rollcall_minute',
    'rollcall_cron_census' => 'rollcall_five_minutes',
    'rollcall_cron_health' => 'rollcall_five_minutes',
    'rollcall_cron_roster' => 'daily',
], rollcall_cron_hooks());
check('two schedules are added to the others', [
    'hourly' => 'kept',
    'rollcall_minute' => ['interval' => 60, 'display' => 'Every minute (Roll Call)'],
    'rollcall_five_minutes' => ['interval' => 300, 'display' => 'Every five minutes (Roll Call)'],
], rollcall_cron_schedules(['hourly' => 'kept']));

// Activation on a single site.
$before = time();
rollcall_activate(false);
check('activation creates the table', 1, count(WP::$fired['dbDelta']));
check('and schedules the four events', array_keys(rollcall_cron_hooks()), array_keys($GLOBALS['scheduled']));
check('thirty seconds out', true, $GLOBALS['scheduled']['rollcall_cron_ship'][0] >= $before + 30 && $GLOBALS['scheduled']['rollcall_cron_ship'][0] <= time() + 30);
check('without switching sites', [], $GLOBALS['switches']);
$GLOBALS['scheduled']['rollcall_cron_ship'] = [5, 'rollcall_minute', 1];
rollcall_schedule_cron();
check('an event already scheduled is left alone', 5, $GLOBALS['scheduled']['rollcall_cron_ship'][0]);
rollcall_deactivate();
check('deactivation clears them', [[], 4], [$GLOBALS['scheduled'], count($GLOBALS['switches'])]);

// A multisite.
WP::reset();
WP::$multisite = true;
WP::$main_site = false;
WP::$blog_id = 3;
$GLOBALS['switches'] = [];
$stopped = false;
try {
    rollcall_activate(false);
} catch (RuntimeException $e) {
    $stopped = true;
}
check('a single-site activation on a multisite stops', [true, 'UAMSWP Roll Call must be network-activated on a multisite.', 'Network activation required', ['back_link' => true]], [$stopped, ...$GLOBALS['died']]);
check('and creates nothing', [false, []], [isset(WP::$fired['dbDelta']), $GLOBALS['scheduled']]);
rollcall_activate(true);
check('network activation schedules on the main site and comes back', [['switch 1', 'restore'], 1, 3], [$GLOBALS['switches'], $GLOBALS['scheduled']['rollcall_cron_ship'][2], WP::$blog_id]);
$GLOBALS['switches'] = [];
rollcall_deactivate();
check('deactivation too', ['switch 1', 'clear rollcall_cron_ship on 1', 'clear rollcall_cron_census on 1', 'clear rollcall_cron_health on 1', 'clear rollcall_cron_roster on 1', 'restore'], $GLOBALS['switches']);

// Self-repair in the admin.
WP::reset();
$GLOBALS['scheduled'] = [];
rollcall_admin_maintenance();
check('a missing schema version creates the table', [1, 4], [count(WP::$fired['dbDelta']), count($GLOBALS['scheduled'])]);
rollcall_admin_maintenance();
check('once', 1, count(WP::$fired['dbDelta']));
$GLOBALS['scheduled'] = [];
WP::$main_site = false;
rollcall_admin_maintenance();
check('a subsite schedules nothing', [], $GLOBALS['scheduled']);

// Integrations.
rollcall_load_integrations();
check('with none of the plugins, no integration loads', [false, false, false], [class_exists('Rollcall_Gravity_Forms', false), class_exists('Rollcall_Form_Marshal', false), class_exists('Rollcall_User_Switching', false)]);
// Declared inside a function, so that they do not exist for the check above.
(static function () {
    class GFForms {}
    final class user_switching {}
})();
define('FMARSHAL_VERSION', '0.3.1');
rollcall_load_integrations();
check('with all three, all load and start', [true, true, true], [hooked('gform_after_save_form', ['Rollcall_Gravity_Forms', 'on_after_save_form']), hooked('form_marshal/event', ['Rollcall_Form_Marshal', 'on_event']), hooked('switch_to_user', ['Rollcall_User_Switching', 'on_switch_to'])]);

finish();
