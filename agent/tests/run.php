<?php

/**
 * The plugin's tests. They need no dependencies and no WordPress.
 * Run: php agent/tests/run.php
 *
 * The checks in this file cover normalization and signing. Each file under cases/ then runs in a
 * process of its own, with the stand-in in wp.php, so that it can define its own constants and
 * load the real classes. coverage.php measures the lines they run.
 *
 * All data is invented: documentation IP ranges and example.org addresses.
 */
// An exit() in anything the checks below reach would end the run with status 0 and no totals,
// and CI would read that as a pass.
$finished = false;
register_shutdown_function(static function () use (&$finished) {
    if (! $finished) {
        echo "FAIL: the run stopped before its totals\n";
        exit(1);
    }
});

define('ABSPATH', __DIR__.'/');
define('ROLLCALL_AGENT_VERSION', '0.1.0-test');

// Minimal WordPress stubs used by the classes under test.
$GLOBALS['rollcall_test_options'] = [];

/**
 * Stub.
 *
 * @param  string  $name  Option.
 * @param  mixed  $fallback  Default.
 * @return mixed
 */
function get_site_option($name, $fallback = false)
{
    return array_key_exists($name, $GLOBALS['rollcall_test_options']) ? $GLOBALS['rollcall_test_options'][$name] : $fallback;
}
$GLOBALS['rollcall_test_filters'] = [];
$GLOBALS['rollcall_test_actions'] = [];
/**
 * Stub: one callback per hook, set in $GLOBALS['rollcall_test_filters'].
 *
 * @param  string  $hook  Hook.
 * @param  mixed  $value  Value.
 * @param  mixed  ...$args  Extra arguments.
 * @return mixed
 */
function apply_filters($hook, $value, ...$args)
{
    if (isset($GLOBALS['rollcall_test_filters'][$hook])) {
        return call_user_func($GLOBALS['rollcall_test_filters'][$hook], $value, ...$args);
    }

    return $value;
}
/**
 * Stub: records each call in $GLOBALS['rollcall_test_actions'], then runs the
 * callback set in $GLOBALS['rollcall_test_filters'] for the hook, if any.
 *
 * @param  string  $hook  Hook.
 * @param  mixed  ...$args  Arguments.
 */
function do_action($hook, ...$args)
{
    $GLOBALS['rollcall_test_actions'][$hook][] = $args;
    if (isset($GLOBALS['rollcall_test_filters'][$hook])) {
        call_user_func($GLOBALS['rollcall_test_filters'][$hook], ...$args);
    }
}
/**
 * Stub.
 *
 * @param  string  $url  URL.
 * @param  int  $component  Component.
 * @return mixed
 */
function wp_parse_url($url, $component = -1)
{
    return parse_url($url, $component);
}
/**
 * Stub.
 *
 * @param  string  $value  Value.
 * @return string
 */
function untrailingslashit($value)
{
    return rtrim($value, '/\\');
}

require __DIR__.'/../includes/class-settings.php';
require __DIR__.'/../includes/class-collector.php';
require __DIR__.'/../includes/class-shipper.php';
require __DIR__.'/../includes/class-content.php';
require __DIR__.'/../includes/class-platform.php';
require __DIR__.'/../includes/class-roster.php';
require __DIR__.'/../includes/class-policy.php';

$failures = 0;
$passes = 0;

/**
 * Assertion helper.
 *
 * @param  string  $label  Label.
 * @param  mixed  $expected  Expected.
 * @param  mixed  $actual  Actual.
 */
function check($label, $expected, $actual)
{
    global $failures, $passes;
    if ($expected === $actual) {
        $passes++;

        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL: {$label}\n  expected: ".var_export($expected, true)."\n  actual:   ".var_export($actual, true)."\n");
}

// Email masking.
check('mask email login', 'j***@example.org', Rollcall_Collector::mask_login('jdoe@example.org'));
check('plain login unchanged', 'jdoe', Rollcall_Collector::mask_login('jdoe'));
check('null login stays null', null, Rollcall_Collector::mask_login(null));
check('leading at is not an email', '@handle', Rollcall_Collector::mask_login('@handle'));
check('trailing at is not an email', 'name@', Rollcall_Collector::mask_login('name@'));
check('login truncated to 60', 60, strlen(Rollcall_Collector::mask_login(str_repeat('a', 90))));
check('masked output has no full address', false, strpos(Rollcall_Collector::mask_login('alex.river@example.org'), 'alex.river') !== false);

// IP validation.
check('ipv4 valid', '192.0.2.10', Rollcall_Collector::clean_ip('192.0.2.10'));
check('ipv4 trimmed', '198.51.100.7', Rollcall_Collector::clean_ip(' 198.51.100.7 '));
check('ipv6 valid', '2001:db8::1', Rollcall_Collector::clean_ip('2001:db8::1'));
check('garbage rejected', null, Rollcall_Collector::clean_ip('203.0.113.999'));
check('header list rejected', null, Rollcall_Collector::clean_ip('203.0.113.5, 198.51.100.2'));
check('non-string rejected', null, Rollcall_Collector::clean_ip(['192.0.2.1']));

// Truncation.
check('ua truncated to 512', 512, strlen(Rollcall_Collector::truncate(str_repeat('x', 900), Rollcall_Collector::UA_MAX)));
check('multibyte truncation counts characters', 'ééé', Rollcall_Collector::truncate('éééé', 3));
check('truncate null', null, Rollcall_Collector::truncate(null, 10));

// Meta cleaning and cap.
check('forbidden keys stripped', ['reason' => 'invalid_username'], Rollcall_Collector::clean_meta(['reason' => 'invalid_username', 'password' => 'x', 'Token' => 'y']));
check('nested forbidden keys stripped', ['outer' => ['ok' => 1]], Rollcall_Collector::clean_meta(['outer' => ['ok' => 1, 'email' => 'a@example.org']]));
check('oversize meta replaced', ['truncated' => true], Rollcall_Collector::clean_meta(['big' => str_repeat('z', 5000)]));
check('small meta kept', ['from' => ['editor'], 'to' => ['administrator']], Rollcall_Collector::clean_meta(['from' => ['editor'], 'to' => ['administrator']]));

// Hashes.
check('email hash normalizes case and space', hash_hmac('sha256', 'pat@example.org', 'salt-0123456789abcdef'), Rollcall_Collector::email_hash('  Pat@Example.org ', 'salt-0123456789abcdef'));
check('email hash null without salt', null, Rollcall_Collector::email_hash('pat@example.org', ''));
$key = '01k6testinstall0000000000.c2VjcmV0LXZhbHVlLWZvci10ZXN0cy1vbmx5';
check('session hash matches census verifier hash', Rollcall_Collector::verifier_hash(hash('sha256', 'tok123'), $key), Rollcall_Collector::session_hash('tok123', $key));
check('session hash null without token', null, Rollcall_Collector::session_hash('', $key));

// Timestamps.
check('now_utc format', 1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', Rollcall_Collector::now_utc()));
check('format_utc', '2026-09-28T17:00:00.000000Z', Rollcall_Collector::format_utc(1790614800));
check('mysql_to_utc with micro', '2026-09-28T17:00:00.123456Z', Rollcall_Shipper::mysql_to_utc('2026-09-28 17:00:00.123456'));
check('mysql_to_utc without micro', '2026-09-28T17:00:00.000000Z', Rollcall_Shipper::mysql_to_utc('2026-09-28 17:00:00'));

// Install ID parsing.
check('install id parsed', '01k6testinstall0000000000', Rollcall_Settings::parse_install_id($key));
check('no dot rejected', '', Rollcall_Settings::parse_install_id('nodotkey'));
check('leading dot rejected', '', Rollcall_Settings::parse_install_id('.secret'));
check('trailing dot rejected', '', Rollcall_Settings::parse_install_id('01k6testinstall0000000000.'));
check('uppercase id rejected', '', Rollcall_Settings::parse_install_id('ABCDEFGHIJKL.secret'));

// Signing.
$json = '{"schema":1,"sequence":1,"sent_at":"2026-09-28T17:00:00.000000Z","agent_version":"0.1.0","events":[]}';
[$bytes, $encoding] = Rollcall_Shipper::encode_body($json, true);
check('gzip used', 'gzip', $encoding);
check('gzip round trip', $json, gzdecode($bytes));
check('signature over gzip bytes', 'sha256='.hash_hmac('sha256', $bytes, $key), Rollcall_Shipper::sign($bytes, $key));
check('signature differs from json signature', false, Rollcall_Shipper::sign($bytes, $key) === Rollcall_Shipper::sign($json, $key));
[$plain, $plain_encoding] = Rollcall_Shipper::encode_body($json, false);
check('plain body unchanged', $json, $plain);
check('plain body has no encoding', '', $plain_encoding);
check('signature format', 1, preg_match('/^sha256=[0-9a-f]{64}$/', Rollcall_Shipper::sign($plain, $key)));

// Backoff.
check('backoff 1', 60, Rollcall_Shipper::backoff_delay(1));
check('backoff 2', 120, Rollcall_Shipper::backoff_delay(2));
check('backoff 4', 480, Rollcall_Shipper::backoff_delay(4));
check('backoff capped', 3600, Rollcall_Shipper::backoff_delay(30));

// Content scope.
check('public post type tracked', true, Rollcall_Content::type_in_scope('post', true));
check('page tracked even if not public', true, Rollcall_Content::type_in_scope('page', false));
check('find-a-doc provider tracked', true, Rollcall_Content::type_in_scope('provider', false));
check('find-a-doc clinical-resource tracked', true, Rollcall_Content::type_in_scope('clinical-resource', false));
check('reusable block skipped even if public', false, Rollcall_Content::type_in_scope('wp_block', true));
check('acf field group skipped', false, Rollcall_Content::type_in_scope('acf-field-group', false));
check('template part skipped', false, Rollcall_Content::type_in_scope('wp_template_part', true));
check('attachment left to media events', false, Rollcall_Content::type_in_scope('attachment', true));
check('non-public custom type skipped', false, Rollcall_Content::type_in_scope('example_private', false));

// Changed fields and publish transitions.
$before = ['title' => 'Visiting Hours', 'slug' => 'visiting-hours', 'status' => 'publish', 'author' => '4', 'template' => 'default'];
check('no tracked change', [], Rollcall_Content::changed_fields($before, $before));
check('title and template changed', ['title', 'template'], Rollcall_Content::changed_fields($before, array_merge($before, ['title' => 'Visitor Hours', 'template' => 'full-width.php'])));
check('unpublish lists status', ['status'], Rollcall_Content::changed_fields($before, array_merge($before, ['status' => 'draft'])));
check('author change', ['author'], Rollcall_Content::changed_fields($before, array_merge($before, ['author' => '9'])));
check('draft to publish is a publish', true, Rollcall_Content::is_publish_transition('publish', 'draft'));
check('scheduled to publish is a publish', true, Rollcall_Content::is_publish_transition('publish', 'future'));
check('new to publish is a publish', true, Rollcall_Content::is_publish_transition('publish', 'new'));
check('republish is not a publish', false, Rollcall_Content::is_publish_transition('publish', 'publish'));
check('restore from trash is not a publish', false, Rollcall_Content::is_publish_transition('publish', 'trash'));
check('unpublish is not a publish', false, Rollcall_Content::is_publish_transition('draft', 'publish'));

// Option redaction.
$salt = 'salt-0123456789abcdef';
check('unwatched option ignored', null, Rollcall_Platform::option_meta('blogname', 'A', 'B', $salt));
check('transient ignored', null, Rollcall_Platform::option_meta('_transient_example', 'A', 'B', $salt));
check('siteurl values sent', ['old' => 'https://old.example.org', 'new' => 'https://new.example.org'], Rollcall_Platform::option_meta('siteurl', 'https://old.example.org', 'https://new.example.org', $salt));
check('first-time option has null old', ['old' => null, 'new' => 'GTM-EXAMPLE1'], Rollcall_Platform::option_meta('options_google_tag_manager_id', null, 'GTM-EXAMPLE1', $salt));
$admin = Rollcall_Platform::option_meta('admin_email', 'old-admin@example.org', 'new-admin@example.org', $salt);
check('admin_email sent as hashes', hash_hmac('sha256', 'new-admin@example.org', $salt), $admin['new_hash']);
check('admin_email address never in meta', false, strpos(json_encode($admin), 'example.org') !== false);
$gf = Rollcall_Platform::option_meta('rg_gforms_key', 'OLDLICENSEVALUE', 'NEWLICENSEVALUE', $salt);
check('gravity forms license withheld', ['values' => 'withheld'], $gf);
check('gravity forms secret withheld', ['values' => 'withheld'], Rollcall_Platform::option_meta('gf_site_secret', 'a', 'b', $salt));
check('site identity scalar sent', ['old' => 'uams', 'new' => 'health'], Rollcall_Platform::option_meta('options_uamswp_template', 'uams', 'health', $salt));
check('site identity array by name only', ['values' => 'not_scalar'], Rollcall_Platform::option_meta('options_uamswp_uams_other_dept', [1], [2], $salt));
check('long value truncated', 200, strlen(Rollcall_Platform::option_meta('home', 'x', str_repeat('y', 300), $salt)['new']));
check('active_plugins diff', ['added' => ['example-seo/example-seo.php'], 'removed' => ['example-forms/example-forms.php']], Rollcall_Platform::option_meta('active_plugins', ['a/a.php', 'example-forms/example-forms.php'], ['a/a.php', 'example-seo/example-seo.php'], $salt));
check('announced plugin not repeated', null, Rollcall_Platform::option_meta('active_plugins', ['a/a.php'], ['a/a.php', 'b/b.php'], $salt, ['b/b.php']));
check('sitewide diff uses keys', ['added' => ['b/b.php'], 'removed' => []], Rollcall_Platform::plugin_list_diff(['a/a.php' => 1], ['a/a.php' => 1, 'b/b.php' => 2], true));

// Manual cron.
check('wp-cron hit with cron disabled', true, Rollcall_Platform::is_manual_cron(true, true, false, '/wp-cron.php?doing_wp_cron=1'));
check('wp-cron spawn with cron enabled is normal', false, Rollcall_Platform::is_manual_cron(true, false, false, '/wp-cron.php'));
check('wp-cli cron run is the system cron', false, Rollcall_Platform::is_manual_cron(true, true, true, ''));
check('not a cron request', false, Rollcall_Platform::is_manual_cron(false, true, false, '/wp-cron.php'));

// Roster.
check('empty install sends one empty page', [[]], Rollcall_Roster::paginate([]));
$paged = Rollcall_Roster::paginate(range(1, 2500));
check('roster page count', 3, count($paged));
check('roster last page size', 500, count($paged[2]));
check('roster pages keep order', 1001, $paged[1][0]);
check('app passwords summary', ['count' => 2, 'last_used_at' => '2026-09-28T17:00:00.000000Z'], Rollcall_Roster::app_password_summary([['uuid' => 'x', 'name' => 'Deploy', 'password' => 'hash', 'last_used' => 1790614000, 'last_ip' => '203.0.113.5'], ['uuid' => 'y', 'last_used' => 1790614800]]));
check('app password summary never carries names or ips', false, strpos(json_encode(Rollcall_Roster::app_password_summary([['name' => 'Deploy', 'last_ip' => '203.0.113.5', 'last_used' => 5]])), 'Deploy') !== false);
check('no app passwords', ['count' => 0, 'last_used_at' => null], Rollcall_Roster::app_password_summary(''));
$role_caps = ['administrator' => ['unfiltered_html' => true], 'editor' => ['unfiltered_html' => true], 'author' => ['edit_posts' => true]];
check('single site editor holds unfiltered_html', [1], Rollcall_Roster::unfiltered_html_blogs(['1' => ['editor' => true]], $role_caps, false, false, false));
check('single site author does not', [], Rollcall_Roster::unfiltered_html_blogs(['1' => ['author' => true]], $role_caps, false, false, false));
check('user-level deny wins', [], Rollcall_Roster::unfiltered_html_blogs(['1' => ['editor' => true, 'unfiltered_html' => false]], $role_caps, false, false, false));
check('user-level grant counts', [1], Rollcall_Roster::unfiltered_html_blogs(['1' => ['author' => true, 'unfiltered_html' => true]], $role_caps, false, false, false));
check('disallowed constant wins', [], Rollcall_Roster::unfiltered_html_blogs(['1' => ['administrator' => true]], $role_caps, false, false, true));
check('multisite editor never holds it', [], Rollcall_Roster::unfiltered_html_blogs(['1' => ['editor' => true], '5' => ['administrator' => true]], [], true, false, false));
check('multisite super admin on their blogs', [1, 5], Rollcall_Roster::unfiltered_html_blogs(['5' => ['editor' => true], '1' => ['administrator' => true]], [], true, true, false));
check('roles filtered to known roles', ['editor'], Rollcall_Roster::roles_from_caps(['editor' => true, 'unfiltered_html' => true, 'author' => false], ['editor' => true, 'author' => true]));
check('display name kept', 'Jordan Doe', Rollcall_Roster::mask_display_name(' Jordan Doe '));
check('email display name masked', 'j***@example.org', Rollcall_Roster::mask_display_name('jdoe@example.org'));
check('empty display name is null', null, Rollcall_Roster::mask_display_name(''));
check('display name truncated', 250, strlen(Rollcall_Roster::mask_display_name(str_repeat('n', 400))));

// Re-entry guard. Looking up the current user can validate a bad auth cookie, which fires
// auth_cookie_bad_hash, which records again. Simulate that loop: it must end with one row.
/**
 * Stand-in queue that counts inserts.
 */
class Rollcall_Queue
{
    /**
     * Inserted events.
     *
     * @var array
     */
    public static $rows = [];

    /**
     * When true, insert() fails like a database error.
     *
     * @var bool
     */
    public static $fail = false;

    /**
     * Stub insert.
     *
     * @param  array  $event  Event.
     * @param  string  $class  Class.
     * @return bool
     */
    public static function insert(array $event, $class)
    {
        if (self::$fail) {
            return false;
        }
        self::$rows[] = $event;

        return true;
    }

    /**
     * Number of prune() calls.
     *
     * @var int
     */
    public static $prunes = 0;

    /**
     * Stub prune.
     *
     * @return int
     */
    public static function prune()
    {
        self::$prunes++;

        return 0;
    }
}
$GLOBALS['rollcall_test_nested'] = 0;
/**
 * Stub that re-enters record(), as core does when it validates a bad cookie.
 *
 * @return int
 */
function get_current_user_id()
{
    $GLOBALS['rollcall_test_nested']++;
    if ($GLOBALS['rollcall_test_nested'] < 50) {
        Rollcall_Collector::record('auth.cookie_bad_hash', 'authentication', null);
    }

    return 0;
}
/**
 * Stub.
 *
 * @param  int  $id  ID.
 * @return false
 */
function get_userdata($id)
{
    return false;
}
/**
 * Stub.
 *
 * @return int
 */
function get_current_blog_id()
{
    return 1;
}
/**
 * Stub.
 *
 * @return string
 */
function wp_generate_uuid4()
{
    return '00000000-0000-4000-8000-000000000000';
}
/**
 * Stub.
 *
 * @param  string  $value  Value.
 * @return string
 */
function wp_strip_all_tags($value)
{
    return strip_tags($value);
}
/**
 * Stub.
 *
 * @param  string  $value  Value.
 * @return string
 */
function wp_check_invalid_utf8($value)
{
    return (string) $value;
}
/**
 * Stub.
 *
 * @param  mixed  $value  Value.
 * @return mixed
 */
function wp_unslash($value)
{
    return $value;
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (test)';
Rollcall_Collector::record('auth.cookie_bad_hash', 'authentication', null);
check('nested record() does not loop', 1, $GLOBALS['rollcall_test_nested']);
check('nested record() queues one row', 1, count(Rollcall_Queue::$rows));
Rollcall_Queue::$rows = [];
Rollcall_Collector::record('auth.cookie_bad_hash', 'authentication', null, ['actor_id' => null]);
check('explicit actor skips the current user lookup', 1, $GLOBALS['rollcall_test_nested']);
check('guard released after each record()', 1, count(Rollcall_Queue::$rows));

// Integrations (step 6).
require_once __DIR__.'/../includes/integrations/gravity-forms.php';
require_once __DIR__.'/../includes/integrations/form-marshal.php';
require_once __DIR__.'/../includes/integrations/uamswp-mcp.php';

check('fm block maps to blocked', 'form_marshal.blocked', Rollcall_Form_Marshal::event_name('block'));
check('fm approve maps to exception_granted', 'form_marshal.exception_granted', Rollcall_Form_Marshal::event_name('exception_approve'));
check('fm expiring warning skipped', null, Rollcall_Form_Marshal::event_name('exception_expiring'));
check('fm unknown action passes through', 'form_marshal.exception_condition', Rollcall_Form_Marshal::event_name('exception_condition'));
check('fm junk characters removed', 'form_marshal.oddaction', Rollcall_Form_Marshal::event_name('odd action!'));
check('fm empty action skipped', null, Rollcall_Form_Marshal::event_name(''));

$gf_summary = Rollcall_Gravity_Forms::notification_summary(
    [
        ['name' => 'Admin Notification', 'isActive' => true, 'to' => 'someone@example.org', 'message' => 'Body text'],
        ['name' => 'User Confirmation', 'isActive' => false, 'to' => '{Email:2}', 'from' => 'web@example.org'],
        'not an array',
    ]
);
check('gf notification summary counts', ['count' => 2, 'active' => 1, 'names' => ['Admin Notification', 'User Confirmation']], $gf_summary);
check('gf notification summary has no addresses', false, strpos(json_encode($gf_summary), '@') !== false);
check('gf notification summary from json string', 1, Rollcall_Gravity_Forms::notification_summary('{"a1":{"name":"Admin","isActive":true,"to":"x@example.org"}}')['count']);
check('gf notification summary of junk', ['count' => 0, 'active' => 0, 'names' => []], Rollcall_Gravity_Forms::notification_summary('junk'));

$now = strtotime('2026-09-29 12:00:00 UTC');
check('mcp finished row is final', true, Rollcall_Mcp_Forwarder::is_final((object) ['outcome' => 'ok', 'created_at' => '2026-09-29 11:59:59'], $now));
check('mcp fresh attempt is not final', false, Rollcall_Mcp_Forwarder::is_final((object) ['outcome' => 'attempt', 'created_at' => '2026-09-29 11:58:00'], $now));
check('mcp abandoned attempt is final', true, Rollcall_Mcp_Forwarder::is_final((object) ['outcome' => 'attempt', 'created_at' => '2026-09-29 11:40:00'], $now));
check('mcp field count', 3, Rollcall_Mcp_Forwarder::field_count('title, content ,status'));
check('mcp field count empty', 0, Rollcall_Mcp_Forwarder::field_count(null));
$mcp_id = Rollcall_Mcp_Forwarder::event_id(3, 42);
check('mcp event id is a v4-shaped uuid', 1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $mcp_id));
check('mcp event id is stable', $mcp_id, Rollcall_Mcp_Forwarder::event_id(3, 42));
check('mcp event id differs per row', false, $mcp_id === Rollcall_Mcp_Forwarder::event_id(3, 43));

// Block list (IP and range matching, expiry).
require_once __DIR__.'/../includes/class-blocklist.php';
$bl_now = 1790700000;
$bl_entries = [
    ['cidr' => '203.0.113.7', 'expires_at' => $bl_now + 3600],
    ['cidr' => '198.51.100.0/24', 'expires_at' => $bl_now + 3600],
    ['cidr' => '192.0.2.9', 'expires_at' => $bl_now - 1],
    ['cidr' => '2001:db8::/48', 'expires_at' => $bl_now + 3600],
];
check('blocklist exact address', true, Rollcall_Blocklist::is_blocked('203.0.113.7', $bl_entries, $bl_now));
check('blocklist neighbor not blocked', false, Rollcall_Blocklist::is_blocked('203.0.113.8', $bl_entries, $bl_now));
check('blocklist inside /24', true, Rollcall_Blocklist::is_blocked('198.51.100.250', $bl_entries, $bl_now));
check('blocklist outside /24', false, Rollcall_Blocklist::is_blocked('198.51.101.1', $bl_entries, $bl_now));
check('blocklist expired entry ignored', false, Rollcall_Blocklist::is_blocked('192.0.2.9', $bl_entries, $bl_now));
check('blocklist ipv6 range', true, Rollcall_Blocklist::is_blocked('2001:db8:0:1::5', $bl_entries, $bl_now));
check('blocklist ipv6 outside', false, Rollcall_Blocklist::is_blocked('2001:db9::1', $bl_entries, $bl_now));
check('blocklist ipv4 never matches ipv6 range', false, Rollcall_Blocklist::matches('32.1.13.184', '2001:db8::/48'));
check('blocklist no address', false, Rollcall_Blocklist::is_blocked(null, $bl_entries, $bl_now));
check('blocklist garbage address', false, Rollcall_Blocklist::is_blocked('not-an-ip', $bl_entries, $bl_now));
check('blocklist odd prefix', true, Rollcall_Blocklist::matches('198.51.100.130', '198.51.100.128/25'));
check('blocklist odd prefix outside', false, Rollcall_Blocklist::matches('198.51.100.127', '198.51.100.128/25'));
check('blocklist bad prefix rejected', null, Rollcall_Blocklist::parse_cidr('198.51.100.0/33'));
check('blocklist bad address rejected', null, Rollcall_Blocklist::parse_cidr('198.51.100/24'));

// Security review fixes.
check('unknown username in the common list stays', 'admin', Rollcall_Collector::mask_unknown_username('admin'));
$unknown_hash = Rollcall_Collector::email_hash('Hunter2!pw9', 'salt-0123456789abcdef');
check('unknown username is sent as a hash prefix', 'unknown-'.substr($unknown_hash, 0, 4), Rollcall_Collector::mask_unknown_username('Hunter2!pw9', $unknown_hash));
check('unknown username keeps none of its characters', false, strpos(Rollcall_Collector::mask_unknown_username('Hunter2!pw9', $unknown_hash), 'Hu') !== false);
check('unknown username is only the prefix and 4 hex characters', 1, preg_match('/^unknown-[0-9a-f]{4}$/', Rollcall_Collector::mask_unknown_username('Hunter2!pw9', $unknown_hash)));
check('same unknown username groups', Rollcall_Collector::mask_unknown_username('Hunter2!pw9', $unknown_hash), Rollcall_Collector::mask_unknown_username(' Hunter2!pw9 ', Rollcall_Collector::email_hash(' Hunter2!pw9 ', 'salt-0123456789abcdef')));
check('unknown username without a salt is unknown', 'unknown', Rollcall_Collector::mask_unknown_username('Hunter2!pw9', null));
check('unknown username ignores a malformed hash', 'unknown', Rollcall_Collector::mask_unknown_username('Hunter2!pw9', 'Hunter2!pw9'));
// A password can contain an @, or be shaped like an address, so neither is masked as one.
foreach (['Not-A@Real-Password1!', 'Summer@2026.fall', 'pat@example.org'] as $typed) {
    $typed_hash = Rollcall_Collector::email_hash($typed, 'salt-0123456789abcdef');
    check('unknown username containing @ is sent as a hash prefix: '.$typed, 'unknown-'.substr($typed_hash, 0, 4), Rollcall_Collector::mask_unknown_username($typed, $typed_hash));
    check('unknown username containing @ without a salt is unknown: '.$typed, 'unknown', Rollcall_Collector::mask_unknown_username($typed));
}
check('ipv4-mapped ipv6 becomes ipv4', '203.0.113.7', Rollcall_Collector::clean_ip('::ffff:203.0.113.7'));
check('blocklist matches ipv4-mapped client', true, Rollcall_Blocklist::matches('::ffff:203.0.113.7', '203.0.113.0/24'));
check('blocklist mapped range entry', true, Rollcall_Blocklist::matches('203.0.113.9', '::ffff:203.0.113.0/120'));
check('blocklist refuses the whole internet', false, Rollcall_Blocklist::acceptable('0.0.0.0/0'));
check('blocklist refuses wide ipv4', false, Rollcall_Blocklist::acceptable('203.0.0.0/16'));
check('blocklist refuses wide ipv6', false, Rollcall_Blocklist::acceptable('2001:db8::/32'));
check('blocklist refuses private', false, Rollcall_Blocklist::acceptable('10.1.2.3'));
check('blocklist refuses loopback', false, Rollcall_Blocklist::acceptable('127.0.0.1'));
check('blocklist accepts a /24', true, Rollcall_Blocklist::acceptable('203.0.113.0/24'));
check('blocklist accepts one address', true, Rollcall_Blocklist::acceptable('198.51.100.44'));
check('422 rows mapped to queue ids', [11, 13], Rollcall_Shipper::rejected_rows(['events.0.meta', 'events.2', 'events.0.ip', 'sequence', 'events.9'], [11, 12, 13]));
check('422 without event paths maps to nothing', [], Rollcall_Shipper::rejected_rows(['sequence'], [11]));
check('mcp request id loses the session prefix', 'a1b2c3d4', Rollcall_Mcp_Forwarder::request_suffix('client-session-xyz:a1b2c3d4'));
check('mcp request id without a session stays', 'plain-id', Rollcall_Mcp_Forwarder::request_suffix('plain-id'));
check('mcp input hash is re-keyed', false, sha1('x') === Rollcall_Mcp_Forwarder::keyed_hash(sha1('x')));
check('mcp empty input hash stays empty', null, Rollcall_Mcp_Forwarder::keyed_hash(''));

check('blocklist ignores an empty login form view', false, Rollcall_Blocklist::attempted(''));
check('blocklist ignores a blank username', false, Rollcall_Blocklist::attempted('   '));
check('blocklist acts on a real username', true, Rollcall_Blocklist::attempted('jdoe'));

// Event class toggles (DECISIONS.md 122).
check('toggles keep allowed classes in a fixed order', ['content', 'platform'], Rollcall_Settings::sanitize_disabled_classes(['platform', 'content', 'content']));
check('toggles drop unknown classes', ['integration'], Rollcall_Settings::sanitize_disabled_classes(['integration', 'bogus', 'Content', '']));
check('toggles never store authentication or identity', [], Rollcall_Settings::sanitize_disabled_classes(['authentication', 'identity']));
check('toggles of a non-array are empty', [], Rollcall_Settings::sanitize_disabled_classes('content'));
check('toggles skip nested values', ['platform'], Rollcall_Settings::sanitize_disabled_classes([['content'], 'platform']));

$GLOBALS['rollcall_test_options']['rollcall_disabled_classes'] = ['content', 'authentication', 'identity'];
Rollcall_Settings::reset_classes_cache();
check('hand-edited option cannot switch off authentication', true, Rollcall_Settings::class_enabled('authentication'));
check('hand-edited option cannot switch off identity', true, Rollcall_Settings::class_enabled('identity'));
check('stored toggle switches content off', false, Rollcall_Settings::class_enabled('content'));
check('unlisted class stays on', true, Rollcall_Settings::class_enabled('platform'));
$GLOBALS['rollcall_test_options']['rollcall_disabled_classes'] = [];
check('toggles are read once per request', false, Rollcall_Settings::class_enabled('content'));
Rollcall_Settings::reset_classes_cache();
check('cache reset reads the option again', true, Rollcall_Settings::class_enabled('content'));

$GLOBALS['rollcall_test_options']['rollcall_disabled_classes'] = ['content', 'platform'];
Rollcall_Settings::reset_classes_cache();
Rollcall_Queue::$rows = [];
$GLOBALS['rollcall_test_actions'] = [];
$no_actor = ['actor_id' => null];
check('disabled class is skipped', false, Rollcall_Collector::record('post.published', 'content', null, $no_actor));
check('disabled platform class is skipped', false, Rollcall_Collector::record('plugin.activated', 'platform', null, $no_actor));
check('authentication still recorded with classes off', true, Rollcall_Collector::record('login.failed', 'authentication', null, $no_actor));
check('identity still recorded with classes off', true, Rollcall_Collector::record('user.created', 'identity', null, $no_actor));
check('enabled class still recorded', true, Rollcall_Collector::record('gf.form_saved', 'integration', null, $no_actor));
check('only enabled classes reach the queue', ['login.failed', 'user.created', 'gf.form_saved'], array_column(Rollcall_Queue::$rows, 'event'));

// rollcall_event_recorded: once per queued event, never for a skipped one.
$recorded = isset($GLOBALS['rollcall_test_actions']['rollcall_event_recorded']) ? $GLOBALS['rollcall_test_actions']['rollcall_event_recorded'] : [];
check('event_recorded fires once per queued event', 3, count($recorded));
check('event_recorded passes the queued event', Rollcall_Queue::$rows[0], $recorded[0][0]);
check('event_recorded passes the class', 'authentication', $recorded[0][1]);
Rollcall_Queue::$fail = true;
$GLOBALS['rollcall_test_actions'] = [];
check('failed insert returns false', false, Rollcall_Collector::record('login.failed', 'authentication', null, $no_actor));
check('event_recorded not fired when the insert fails', false, isset($GLOBALS['rollcall_test_actions']['rollcall_event_recorded']));
Rollcall_Queue::$fail = false;

$GLOBALS['rollcall_test_filters']['rollcall_event_recorded'] = function () {
    throw new RuntimeException('listener failed');
};
check('a throwing listener does not break recording', true, Rollcall_Collector::record('logout', 'authentication', null, $no_actor));
$GLOBALS['rollcall_test_filters']['rollcall_event_recorded'] = function ($event) {
    $GLOBALS['rollcall_test_nested_result'] = Rollcall_Collector::record('logout', 'authentication', null, ['actor_id' => null]);
};
Rollcall_Queue::$rows = [];
Rollcall_Collector::record('logout', 'authentication', null, $no_actor);
check('listener cannot record inside the guard', false, $GLOBALS['rollcall_test_nested_result']);
check('listener recording adds no row', 1, count(Rollcall_Queue::$rows));
unset($GLOBALS['rollcall_test_filters']['rollcall_event_recorded']);

// rollcall_collect_event keeps the final say over the stored toggles.
$GLOBALS['rollcall_test_filters']['rollcall_collect_event'] = function ($collect, $name, $class) {
    if ($name === 'post.published') {
        return true;
    }
    if ($name === 'login.failed') {
        return false;
    }

    return $collect;
};
Rollcall_Queue::$rows = [];
$GLOBALS['rollcall_test_actions'] = [];
check('filter re-enables an event in a disabled class', true, Rollcall_Collector::record('post.published', 'content', null, $no_actor));
check('filter leaves other events in the disabled class off', false, Rollcall_Collector::record('post.trashed', 'content', null, $no_actor));
check('filter can still drop an authentication event', false, Rollcall_Collector::record('login.failed', 'authentication', null, $no_actor));
check('filter receives the stored setting', true, Rollcall_Collector::should_collect('logout', 'authentication') && ! Rollcall_Collector::should_collect('plugin.deleted', 'platform'));
check('event_recorded fired only for the queued one', 1, count($GLOBALS['rollcall_test_actions']['rollcall_event_recorded']));
unset($GLOBALS['rollcall_test_filters']['rollcall_collect_event']);
$GLOBALS['rollcall_test_options']['rollcall_disabled_classes'] = [];
Rollcall_Settings::reset_classes_cache();

// Phase 3 policies: off by default, a filter can opt a site in.
foreach (Rollcall_Policy::KNOWN as $policy) {
    check("policy {$policy} off by default", false, Rollcall_Policy::enabled($policy));
}
check('four known policies', ['terminate_older_session', 'force_reauth_days', 'new_device_email', 'blocklist_thresholds'], Rollcall_Policy::KNOWN);
$GLOBALS['rollcall_test_filters']['rollcall_policy_enabled'] = function ($on, $policy, $blog_id) {
    $GLOBALS['rollcall_test_policy_blog'] = $blog_id;

    return $policy === Rollcall_Policy::NEW_DEVICE_EMAIL && $blog_id === 7 ? true : $on;
};
check('filter opts one site into a policy', true, Rollcall_Policy::enabled(Rollcall_Policy::NEW_DEVICE_EMAIL, 7));
check('other sites stay off', false, Rollcall_Policy::enabled(Rollcall_Policy::NEW_DEVICE_EMAIL, 8));
check('other policies stay off', false, Rollcall_Policy::enabled(Rollcall_Policy::FORCE_REAUTH_DAYS, 7));
Rollcall_Policy::enabled(Rollcall_Policy::FORCE_REAUTH_DAYS);
check('null site means the current site', 1, $GLOBALS['rollcall_test_policy_blog']);
$GLOBALS['rollcall_test_filters']['rollcall_policy_enabled'] = function () {
    return 1;
};
check('policy needs a real true from the filter', false, Rollcall_Policy::enabled(Rollcall_Policy::TERMINATE_OLDER_SESSION, 1));
$GLOBALS['rollcall_test_filters']['rollcall_policy_enabled'] = function () {
    return true;
};
check('unknown policy is off even when the filter says yes', false, Rollcall_Policy::enabled('terminate_every_session', 1));
unset($GLOBALS['rollcall_test_filters']['rollcall_policy_enabled']);

// Review fixes for 0.6.1 (DECISIONS.md 160 to 164).
$GLOBALS['rollcall_test_nested'] = 100; // The get_current_user_id() stub stops re-entering record().
$GLOBALS['rollcall_test_hooks'] = [];
$GLOBALS['rollcall_test_multisite'] = true;
$GLOBALS['rollcall_test_main_site'] = true;
/**
 * Stub: registers a callback for rollcall_test_fire().
 *
 * @param  string  $hook  Hook.
 * @param  callable  $callback  Callback.
 * @param  int  $priority  Priority (unused).
 * @param  int  $args  Accepted args.
 * @return bool
 */
function add_action($hook, $callback, $priority = 10, $args = 1)
{
    $GLOBALS['rollcall_test_hooks'][$hook][] = [$callback, $args];

    return true;
}
/**
 * Runs the callbacks registered with the add_action() stub, passing as many
 * arguments as each one accepts, as core does.
 *
 * @param  string  $hook  Hook.
 * @param  mixed  ...$args  Arguments.
 */
function rollcall_test_fire($hook, ...$args)
{
    $registered = isset($GLOBALS['rollcall_test_hooks'][$hook]) ? $GLOBALS['rollcall_test_hooks'][$hook] : [];
    foreach ($registered as $entry) {
        call_user_func_array($entry[0], array_slice($args, 0, $entry[1]));
    }
}
/**
 * Stub that follows core's update_network_option() order (wp-includes/option.php):
 * nothing when the value is unchanged, the add path when the option is new, and on a
 * single site update_option() (with its option hooks) before the network option hooks.
 *
 * @param  string  $option  Option.
 * @param  mixed  $value  Value.
 * @return bool
 */
function update_site_option($option, $value)
{
    $exists = array_key_exists($option, $GLOBALS['rollcall_test_options']);
    $old = $exists ? $GLOBALS['rollcall_test_options'][$option] : false;
    if ($value === $old) {
        return false;
    }
    $GLOBALS['rollcall_test_options'][$option] = $value;
    $multi = $GLOBALS['rollcall_test_multisite'];
    if (! $exists) {
        if (! $multi) {
            rollcall_test_fire("add_option_{$option}", $option, $value);
            rollcall_test_fire('added_option', $option, $value);
        }
        rollcall_test_fire("add_site_option_{$option}", $option, $value, 1);
        rollcall_test_fire('add_site_option', $option, $value, 1);

        return true;
    }
    if (! $multi) {
        rollcall_test_fire("update_option_{$option}", $old, $value, $option);
        rollcall_test_fire('updated_option', $option, $old, $value);
    }
    rollcall_test_fire("update_site_option_{$option}", $option, $value, $old, 1);
    rollcall_test_fire('update_site_option', $option, $value, $old, 1);

    return true;
}
/**
 * Stub that follows core's delete_network_option() order.
 *
 * @param  string  $option  Option.
 * @return bool
 */
function delete_site_option($option)
{
    rollcall_test_fire("pre_delete_site_option_{$option}", $option, 1);
    if (! array_key_exists($option, $GLOBALS['rollcall_test_options'])) {
        return false;
    }
    if (! $GLOBALS['rollcall_test_multisite']) {
        rollcall_test_fire('delete_option', $option);
    }
    unset($GLOBALS['rollcall_test_options'][$option]);
    if (! $GLOBALS['rollcall_test_multisite']) {
        rollcall_test_fire("delete_option_{$option}", $option);
        rollcall_test_fire('deleted_option', $option);
    }
    rollcall_test_fire("delete_site_option_{$option}", $option, 1);

    return true;
}
/**
 * Stub.
 *
 * @return bool
 */
function is_multisite()
{
    return $GLOBALS['rollcall_test_multisite'];
}
/**
 * Stub.
 *
 * @return bool
 */
function is_main_site()
{
    return $GLOBALS['rollcall_test_main_site'];
}

// Finding 1: the cap rules run on an unconfigured install (no hub constants in tests).
define('DB_NAME', 'rollcall_test');
/**
 * Stand-in $wpdb: the named lock is always free.
 */
class Rollcall_Test_Wpdb
{
    /**
     * Table prefix.
     *
     * @var string
     */
    public $base_prefix = 'wp_';

    /**
     * Stub.
     *
     * @param  string  $query  Query.
     * @param  mixed  ...$args  Arguments.
     * @return string
     */
    public function prepare($query, ...$args)
    {
        return $query;
    }

    /**
     * Stub: GET_LOCK answers 1.
     *
     * @param  string  $query  Query.
     * @return string
     */
    public function get_var($query)
    {
        return '1';
    }

    /**
     * Stub.
     *
     * @param  string  $query  Query.
     * @return int
     */
    public function query($query)
    {
        return 1;
    }
}
$GLOBALS['wpdb'] = new Rollcall_Test_Wpdb;
check('tests run unconfigured', false, Rollcall_Settings::is_configured());
Rollcall_Queue::$prunes = 0;
Rollcall_Shipper::cron_ship();
check('unconfigured cron run applies the cap rules', 1, Rollcall_Queue::$prunes);
$GLOBALS['rollcall_test_main_site'] = false;
Rollcall_Shipper::cron_ship();
check('a subsite cron run does not prune', 1, Rollcall_Queue::$prunes);
$GLOBALS['rollcall_test_main_site'] = true;
$GLOBALS['rollcall_test_multisite'] = false;
Rollcall_Shipper::cron_ship();
check('a single-site unconfigured cron run prunes', 2, Rollcall_Queue::$prunes);
$GLOBALS['rollcall_test_multisite'] = true;

// Finding 2: rollcall.classes_changed.
$classes_events = function () {
    return array_values(
        array_filter(
            Rollcall_Queue::$rows,
            function ($e) {
                return $e['event'] === Rollcall_Settings::CLASSES_EVENT;
            }
        )
    );
};
foreach ([true, false] as $multi) {
    $label = $multi ? 'multisite' : 'single site';
    $GLOBALS['rollcall_test_multisite'] = $multi;
    $GLOBALS['rollcall_test_hooks'] = [];
    Rollcall_Settings::register_option_hooks($multi);
    unset($GLOBALS['rollcall_test_options']['rollcall_disabled_classes']);
    Rollcall_Settings::reset_classes_cache();
    Rollcall_Queue::$rows = [];

    Rollcall_Settings::store_classes(['content', 'integration']);
    $ev = $classes_events();
    check("{$label}: form save that turns platform off records once", 1, count($ev));
    check("{$label}: platform is off after the save", false, Rollcall_Settings::class_enabled('platform'));
    check("{$label}: object type", 'option', isset($ev[0]) ? $ev[0]['object_type'] : null);
    check("{$label}: label", 'Roll Call event classes', isset($ev[0]) ? $ev[0]['object_label'] : null);
    check("{$label}: object id is the option", 'rollcall_disabled_classes', isset($ev[0]) ? $ev[0]['object_id'] : null);
    check("{$label}: from and to", ['from' => [], 'to' => ['platform']], isset($ev[0]) ? (array) $ev[0]['meta'] : null);

    Rollcall_Queue::$rows = [];
    Rollcall_Settings::store_classes(['content', 'integration']);
    check("{$label}: unchanged form save records nothing", 0, count($classes_events()));

    Rollcall_Queue::$rows = [];
    update_site_option('rollcall_disabled_classes', ['platform', 'authentication']);
    check("{$label}: a locked class added by hand changes nothing", 0, count($classes_events()));

    Rollcall_Queue::$rows = [];
    update_site_option('rollcall_disabled_classes', ['integration', 'content', 'platform']);
    $ev = $classes_events();
    check("{$label}: direct option update records once, platform still off", 1, count($ev));
    check("{$label}: lists are sorted", ['from' => ['platform'], 'to' => ['content', 'integration', 'platform']], isset($ev[0]) ? (array) $ev[0]['meta'] : null);
    check("{$label}: the toggle cache is refreshed", false, Rollcall_Settings::class_enabled('content'));

    Rollcall_Queue::$rows = [];
    delete_site_option('rollcall_disabled_classes');
    $ev = $classes_events();
    check("{$label}: deleting the option records once", 1, count($ev));
    check("{$label}: delete turns every class on", ['from' => ['content', 'integration', 'platform'], 'to' => []], isset($ev[0]) ? (array) $ev[0]['meta'] : null);
}
$GLOBALS['rollcall_test_multisite'] = true;

$GLOBALS['rollcall_test_options']['rollcall_disabled_classes'] = ['platform'];
Rollcall_Settings::reset_classes_cache();
check('classes event collected while platform is off', true, Rollcall_Collector::should_collect(Rollcall_Settings::CLASSES_EVENT, 'platform'));
check('other platform events stay off', false, Rollcall_Collector::should_collect('plugin.activated', 'platform'));
$GLOBALS['rollcall_test_filters']['rollcall_collect_event'] = function ($collect, $name) {
    return $name === Rollcall_Settings::CLASSES_EVENT ? false : $collect;
};
check('the filter keeps the final say over the classes event', false, Rollcall_Collector::should_collect(Rollcall_Settings::CLASSES_EVENT, 'platform'));
unset($GLOBALS['rollcall_test_filters']['rollcall_collect_event']);
$GLOBALS['rollcall_test_options']['rollcall_disabled_classes'] = [];
Rollcall_Settings::reset_classes_cache();

// Finding 3: login.failed for an unknown username carries a hash prefix.
/**
 * Stub.
 *
 * @param  string  $value  Value.
 * @return bool
 */
function is_email($value)
{
    return strpos((string) $value, '@') !== false;
}
/**
 * Stub: no account exists.
 *
 * @param  string  $field  Field.
 * @param  string  $value  Value.
 * @return false
 */
function get_user_by($field, $value)
{
    return false;
}
$GLOBALS['rollcall_test_options']['rollcall_email_salt'] = 'salt-0123456789abcdef';
Rollcall_Queue::$rows = [];
Rollcall_Collector::on_login_failed('Hunter2!pw9');
$failed_meta = (array) Rollcall_Queue::$rows[0]['meta'];
check('login.failed username is unknown plus 4 hex characters', 1, preg_match('/^unknown-[0-9a-f]{4}$/', (string) $failed_meta['username']));
check('login.failed sends no username_hash for an unmatched name', null, $failed_meta['username_hash']);
check('login.failed prefix is the start of the salted hash', 'unknown-'.substr(Rollcall_Collector::email_hash('Hunter2!pw9', 'salt-0123456789abcdef'), 0, 4), $failed_meta['username']);
check('login.failed user_login matches the shown name', $failed_meta['username'], Rollcall_Queue::$rows[0]['user_login']);
check('login.failed payload holds no part of the typed name', false, strpos(json_encode(Rollcall_Queue::$rows[0]), 'Hunter') !== false);
unset($GLOBALS['rollcall_test_options']['rollcall_email_salt']);

// Finding 4: option.changed watches an explicit list.
Rollcall_Platform::reset_watch_cache();
check('unlisted options_uamswp_ name is not watched', null, Rollcall_Platform::option_meta('options_uamswp_new_secret', 'a', 'b', $salt));
check('acf field key option is not watched', null, Rollcall_Platform::option_meta('_options_uamswp_template', 'field_1', 'field_2', $salt));
check('listed hyphenated identity option is watched', ['old' => null, 'new' => '7'], Rollcall_Platform::option_meta('options_uamswp_institute_digi-health_dept', null, '7', $salt));
$GLOBALS['rollcall_test_filters']['rollcall_watched_options'] = function ($names) {
    $names[] = 'example_custom_flag';
    $names[] = 'gf_site_secret';

    return array_values(array_diff($names, ['home']));
};
Rollcall_Platform::reset_watch_cache();
check('filter adds an option', ['old' => '0', 'new' => '1'], Rollcall_Platform::option_meta('example_custom_flag', '0', '1', $salt));
check('filter removes an option', null, Rollcall_Platform::option_meta('home', 'a', 'b', $salt));
check('filter cannot reveal a name-only option', ['values' => 'withheld'], Rollcall_Platform::option_meta('gf_site_secret', 'a', 'b', $salt));
$GLOBALS['rollcall_test_filters']['rollcall_watched_options'] = function () {
    return 'not a list';
};
Rollcall_Platform::reset_watch_cache();
check('a broken filter watches no value options', null, Rollcall_Platform::option_meta('siteurl', 'a', 'b', $salt));
check('a broken filter keeps admin_email', true, Rollcall_Platform::is_watched('admin_email'));
unset($GLOBALS['rollcall_test_filters']['rollcall_watched_options']);
Rollcall_Platform::reset_watch_cache();

// The files under cases/. One passes only if it exits 0 and prints its totals: a file that
// stopped early, for whatever reason, must not read as a pass. coverage.php runs them itself.
// Listed with scandir(), because glob() reads brackets in the checkout's path as a pattern.
$cases = preg_grep('/\.php$/', (array) scandir(__DIR__.'/cases'));
if ($cases === []) {
    $failures++;
    echo "FAIL: no files under cases/\n";
}
foreach (defined('ROLLCALL_TEST_COVERAGE') ? [] : $cases as $name) {
    $case = __DIR__.'/cases/'.$name;
    $output = [];
    $status = 0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($case).' 2>&1', $output, $status);
    $totals = preg_match('/^(\d+) passed, (\d+) failed$/', (string) end($output), $m) === 1;
    $passed = $totals ? (int) $m[1] : 0;
    $failed = $totals ? (int) $m[2] : 0;
    $passes += $passed;
    $failures += $failed;
    if ($status !== 0 || ! $totals) {
        $failures += $failed > 0 ? 0 : 1;
        echo 'FAIL: cases/'.basename($case)." (status {$status})\n".implode("\n", $output)."\n";
    }
}

echo sprintf("%d passed, %d failed\n", $passes, $failures);
$finished = true;
exit($failures > 0 ? 1 : 0);
