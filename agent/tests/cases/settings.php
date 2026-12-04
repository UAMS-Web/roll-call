<?php

/**
 * Settings: what makes a configuration usable, the status rows, the screen, and the class form.
 * The checks run before the constants exist, then as they are defined one at a time.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-queue', 'class-collector', 'class-blocklist'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}

class Redirected extends RuntimeException {}

function esc_html($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}

function esc_attr($text)
{
    return esc_html($text);
}

function esc_url($url)
{
    return $url;
}

function esc_html__($text, $domain = 'default')
{
    return esc_html($text);
}

function add_submenu_page(...$args)
{
    $GLOBALS['menus'][] = $args;
}

function add_options_page(...$args)
{
    $GLOBALS['menus'][] = $args;
}

function current_user_can($cap)
{
    $GLOBALS['asked'][] = $cap;

    return $GLOBALS['can'];
}

function wp_die($message = '', $title = '', $args = [])
{
    throw new RuntimeException("{$args['response']} {$message}");
}

/** As WordPress does, ends the request when the nonce is bad. */
function check_admin_referer($action)
{
    $GLOBALS['referers'][] = $action;
    if (! empty($GLOBALS['bad_referer'])) {
        throw new RuntimeException('bad referer');
    }
}

function sanitize_key($key)
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function add_query_arg($key, $value, $url)
{
    return $url.(strpos($url, '?') === false ? '?' : '&')."{$key}={$value}";
}

function admin_url($path = '')
{
    return 'https://clinic.example.org/wp-admin/'.$path;
}

function network_admin_url($path = '')
{
    return 'https://clinic.example.org/wp-admin/network/'.$path;
}

/** Throws where WordPress would redirect and the handler would then exit. */
function wp_safe_redirect($url)
{
    throw new Redirected($url);
}

function wp_nonce_field($action)
{
    echo '<nonce '.$action.'>';
}

function checked($value, $current = true, $display = true)
{
    return $value === $current ? " checked='checked'" : '';
}

function submit_button($text)
{
    echo '<submit '.$text.'>';
}

function render()
{
    ob_start();
    Rollcall_Settings::render();

    return ob_get_clean();
}

$GLOBALS['menus'] = $GLOBALS['asked'] = $GLOBALS['referers'] = [];

// What each kind of install registers.
Rollcall_Settings::init();
check('the single site hooks, with their arguments', [
    'add_option_rollcall_disabled_classes on_classes_added 10 2',
    'admin_menu site_menu 10 1',
    'admin_post_rollcall_classes save_classes 10 1',
    'delete_option before_classes_deleted 10 1',
    'delete_option_rollcall_disabled_classes on_classes_deleted 10 0',
    'login_message login_message 10 1',
    'update_option_rollcall_disabled_classes on_classes_updated_site 10 2',
], registered(Rollcall_Settings::class));
check('single site screen and form', [true, true, true], [hooked('login_message', [Rollcall_Settings::class, 'login_message']), hooked('admin_menu', [Rollcall_Settings::class, 'site_menu']), hooked('admin_post_rollcall_classes', [Rollcall_Settings::class, 'save_classes'])]);
check('single site option hooks', true, hooked('add_option_rollcall_disabled_classes', [Rollcall_Settings::class, 'on_classes_added']));
WP::$multisite = true;
WP::$hooks = [];
Rollcall_Settings::init();
check('the network hooks, with their arguments', [
    'add_site_option_rollcall_disabled_classes on_classes_added 10 2',
    'delete_site_option_rollcall_disabled_classes on_classes_deleted 10 0',
    'login_message login_message 10 1',
    'network_admin_edit_rollcall_classes save_classes 10 1',
    'network_admin_menu network_menu 10 1',
    'pre_delete_site_option_rollcall_disabled_classes before_classes_deleted 10 1',
    'update_site_option_rollcall_disabled_classes on_classes_updated_network 10 3',
], registered(Rollcall_Settings::class));
check('network screen and form', [true, true, false], [hooked('network_admin_menu', [Rollcall_Settings::class, 'network_menu']), hooked('network_admin_edit_rollcall_classes', [Rollcall_Settings::class, 'save_classes']), isset(WP::$hooks['admin_menu'])]);
check('network option hooks', true, hooked('add_site_option_rollcall_disabled_classes', [Rollcall_Settings::class, 'on_classes_added']));
WP::reset();
WP::$hooks = [];

Rollcall_Settings::site_menu();
Rollcall_Settings::network_menu();
check('the two menu pages', [['Roll Call', 'Roll Call', 'manage_options', 'rollcall', [Rollcall_Settings::class, 'render']], ['settings.php', 'Roll Call', 'Roll Call', 'manage_network_options', 'rollcall', [Rollcall_Settings::class, 'render']]], $GLOBALS['menus']);
check('login notice follows the message', 'x<p class="message rollcall-notice">Access to this system is logged.</p>', Rollcall_Settings::login_message('x'));

// Configuration, one constant at a time.
check('no URL', 'ROLLCALL_HUB_URL is not defined in wp-config.php.', Rollcall_Settings::config_problem());
check('empty values', ['', '', '', '', false], [Rollcall_Settings::hub_url(), Rollcall_Settings::install_key(), Rollcall_Settings::install_id(), Rollcall_Settings::hub_host(), Rollcall_Settings::is_dev_host()]);

// The status rows of an install that has done nothing.
$db = $GLOBALS['wpdb'];
check('status rows', [
    'Configured' => 'no (ROLLCALL_HUB_URL is not defined in wp-config.php.)',
    'Hub host' => '-',
    'Install ID' => '-',
    'Agent version' => '0.1.0-test',
    'Queue depth' => '0',
    'Oldest queued' => '-',
    'Dropped by cap' => '0',
    'Sequence events' => '0',
    'Sequence sessions' => '0',
    'Sequence health' => '0',
    'Sequence accounts' => '0',
    'Backoff until' => 'none',
    'Last ship' => 'never',
    'Last census' => 'never',
    'Last health ping' => 'never',
    'Last roster' => 'never',
    'Block list' => '0 entries (not received yet)',
    'Last error' => 'none',
    'Email salt known' => 'no',
    'Event classes off' => 'none',
], Rollcall_Settings::status_rows());

define('ROLLCALL_HUB_URL', ' http://Hub.example.org/ ');
check('URL is trimmed', 'http://Hub.example.org', Rollcall_Settings::hub_url());
check('host is lowercased', 'hub.example.org', Rollcall_Settings::hub_host());
check('no key', 'ROLLCALL_INSTALL_KEY is not defined in wp-config.php.', Rollcall_Settings::config_problem());
define('ROLLCALL_INSTALL_KEY', ' exampleinstall01.not-a-real-secret ');
check('key is trimmed', 'exampleinstall01.not-a-real-secret', Rollcall_Settings::install_key());
check('http is refused', ['ROLLCALL_HUB_URL must use https.', false], [Rollcall_Settings::config_problem(), Rollcall_Settings::is_configured()]);

$later = time() + 600;
$db->answer('SELECT COUNT', '4');
$db->answer('SELECT MIN', '2026-09-28 17:00:00');
WP::$options = [
    'rollcall_dropped' => '2', 'rollcall_seq_events' => 5, 'rollcall_seq_sessions' => 6, 'rollcall_seq_health' => 7, 'rollcall_seq_accounts' => 8,
    'rollcall_backoff_until' => $later, 'rollcall_last_ship' => 1790614800, 'rollcall_last_census' => 1790614800, 'rollcall_last_health' => 1790614800,
    'rollcall_last_roster' => 1790614800, 'rollcall_last_roster_count' => 12, 'rollcall_last_error' => 'boom', 'rollcall_email_salt' => 'salt-salt-salt-salt',
    'rollcall_blocklist' => ['version' => '0123456789abcdef', 'entries' => [['cidr' => '203.0.113.7', 'expires_at' => 1]]],
    'rollcall_disabled_classes' => ['content', 'platform'],
];
Rollcall_Settings::reset_classes_cache();
$at = '2026-09-28 17:00:00 UTC';
check('status rows of a working install', [
    'Configured' => 'no (ROLLCALL_HUB_URL must use https.)',
    'Hub host' => 'hub.example.org',
    'Install ID' => 'exampleinstall01',
    'Agent version' => '0.1.0-test',
    'Queue depth' => '4',
    'Oldest queued' => '2026-09-28 17:00:00 UTC',
    'Dropped by cap' => '2',
    'Sequence events' => '5',
    'Sequence sessions' => '6',
    'Sequence health' => '7',
    'Sequence accounts' => '8',
    'Backoff until' => gmdate('Y-m-d H:i:s', $later).' UTC',
    'Last ship' => $at,
    'Last census' => $at,
    'Last health ping' => $at,
    'Last roster' => $at.' (12 accounts)',
    'Block list' => '1 entries (version 01234567)',
    'Last error' => 'boom',
    'Email salt known' => 'yes',
    'Event classes off' => 'content, platform',
], Rollcall_Settings::status_rows());
WP::$options['rollcall_email_salt'] = ['not text'];
check('a salt that is not text is none', '', Rollcall_Settings::email_salt());

// The screen.
$GLOBALS['can'] = false;
check('nothing is shown without the capability', '', render());
check('single site capability', 'manage_options', end($GLOBALS['asked']));
$GLOBALS['can'] = true;
WP::$options['rollcall_last_error'] = '<script>';
$html = render();
check('the screen', true, strpos($html, '<div class="wrap"><h1>Roll Call</h1>') === 0);
check('no saved notice', false, strpos($html, 'Event classes saved.') !== false);
check('status values are escaped', true, strpos($html, '<th scope="row">Last error</th><td>&lt;script&gt;</td>') !== false);
check('the install key is never printed', false, strpos($html, 'not-a-real-secret') !== false);
check('single site form posts an action', [true, true], [strpos($html, 'action="https://clinic.example.org/wp-admin/admin-post.php"') !== false, strpos($html, '<input type="hidden" name="action" value="rollcall_classes">') !== false]);
check('nonce and button', [true, true], [strpos($html, '<nonce rollcall_classes>') !== false, strpos($html, '<submit Save event classes>') !== false]);
check('two classes are locked', 2, substr_count($html, 'checked disabled'));
check('a class that is off is unchecked', true, strpos($html, 'value="content"> Content') !== false);
check('a class that is on is checked', true, strpos($html, "value=\"integration\" checked='checked'> Integrations") !== false);

$_GET['rollcall-saved'] = '1';
WP::$multisite = true;
$html = render();
check('saved notice', true, strpos($html, '<p>Event classes saved.</p>') !== false);
check('network form', [true, false], [strpos($html, 'action="https://clinic.example.org/wp-admin/network/edit.php?action=rollcall_classes"') !== false, strpos($html, 'name="action"') !== false]);
check('network capability', 'manage_network_options', end($GLOBALS['asked']));

// Saving.
$save = static function () {
    try {
        Rollcall_Settings::save_classes();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};
$GLOBALS['can'] = false;
unset(WP::$options['rollcall_disabled_classes']);
check('saving needs the capability', ['403 You are not allowed to change Roll Call settings.', false], [$save(), isset(WP::$options['rollcall_disabled_classes'])]);
check('saving asks for the same capability as the screen', 'manage_network_options', end($GLOBALS['asked']));
$GLOBALS['can'] = true;
$GLOBALS['bad_referer'] = true;
check('a bad referer stops the save before anything is stored', ['bad referer', false], [$save(), isset(WP::$options['rollcall_disabled_classes'])]);
$GLOBALS['bad_referer'] = false;
$GLOBALS['referers'] = [];
$_POST = ['rollcall_enabled_classes' => ['Content', ['nested'], 'bogus']];
check('network save redirects to the screen', 'https://clinic.example.org/wp-admin/network/settings.php?page=rollcall&rollcall-saved=1', $save());
check('the referer is checked', ['rollcall_classes'], $GLOBALS['referers']);
check('classes left unchecked are stored as off', ['platform', 'integration'], WP::$options['rollcall_disabled_classes']);
check('and read back at once', ['platform', 'integration'], Rollcall_Settings::disabled_classes());
WP::$multisite = false;
$_POST = [];
check('single site save redirects to its screen', 'https://clinic.example.org/wp-admin/options-general.php?page=rollcall&rollcall-saved=1', $save());
check('nothing checked switches all three off', ['content', 'platform', 'integration'], WP::$options['rollcall_disabled_classes']);

// Deleting the option records the change from what it held.
WP::reset();
Rollcall_Settings::reset_classes_cache();
WP::$options['rollcall_disabled_classes'] = ['content'];
Rollcall_Settings::before_classes_deleted('blogname');
Rollcall_Settings::on_classes_deleted();
check('another option being deleted is ignored', [], $GLOBALS['wpdb']->inserts);
Rollcall_Settings::before_classes_deleted('rollcall_disabled_classes');
delete_site_option('rollcall_disabled_classes');
Rollcall_Settings::on_classes_deleted();
$event = json_decode($GLOBALS['wpdb']->inserts[0][1]['payload'], true);
check('the delete is recorded', ['rollcall.classes_changed', 'option', 'rollcall_disabled_classes', 'Roll Call event classes', ['from' => ['content'], 'to' => []]], [$event['event'], $event['object_type'], $event['object_id'], $event['object_label'], $event['meta']]);

finish();
