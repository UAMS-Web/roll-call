<?php

/**
 * The session census, the last_seen touch, and the roster queries.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-collector', 'class-census', 'class-roster'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

function wp_roles()
{
    return (object) ['roles' => ['editor' => ['capabilities' => ['unfiltered_html' => true]], 'author' => []]];
}

/** The touch happens once per request; this starts another. */
function new_request()
{
    (new ReflectionProperty(Rollcall_Census::class, 'touched'))->setValue(null, false);
}

Rollcall_Census::init();
check('touch on admin_init', true, hooked('admin_init', [Rollcall_Census::class, 'touch_last_seen']));
check('both hooks, with their arguments', ['admin_init touch_last_seen 10 1', 'heartbeat_received touch_on_heartbeat 10 1'], registered(Rollcall_Census::class));

// last_seen.
new_request();
Rollcall_Census::touch_last_seen();
check('no user, no write', [], WP::$meta);
new_request();
WP::$current_user = 5;
$before = time();
check('heartbeat passes its response through', ['a' => 1], Rollcall_Census::touch_on_heartbeat(['a' => 1]));
check('the user is touched', true, WP::$meta[5]['rollcall_last_seen'] >= $before);
WP::$meta[5]['rollcall_last_seen'] = 1;
Rollcall_Census::touch_last_seen();
check('only once per request', 1, WP::$meta[5]['rollcall_last_seen']);
new_request();
$recent = time() - 100;
WP::$meta[5]['rollcall_last_seen'] = $recent;
Rollcall_Census::touch_last_seen();
check('not again within two minutes', $recent, WP::$meta[5]['rollcall_last_seen']);
new_request();
WP::$meta[5]['rollcall_last_seen'] = time() - 121;
Rollcall_Census::touch_last_seen();
check('again after two minutes', true, WP::$meta[5]['rollcall_last_seen'] >= $before);

// Snapshot of an empty session store.
WP::reset();
$db = $GLOBALS['wpdb'];
$db->answer('um.meta_key', null);
$snapshot = Rollcall_Census::snapshot();
check('no sessions', [[], true], [$snapshot['sessions'], $snapshot['census']['complete']]);
check('with no users, one query only', 1, count($db->log));

// Snapshot.
WP::reset();
$db = $GLOBALS['wpdb'];
WP::$options['rollcall_email_salt'] = 'salt-salt-salt-salt';
$later = time() + 3600;
$db->answer('um.meta_key', [
    (object) ['user_id' => '7', 'user_login' => 'jdoe@example.org', 'user_email' => 'JDoe@example.org', 'meta_value' => serialize([
        'verifier-a' => ['expiration' => $later, 'login' => 1790614800, 'ip' => '203.0.113.5', 'ua' => str_repeat('u', 600)],
        'verifier-old' => ['expiration' => time() - 10],
        'verifier-no-expiry' => ['login' => 1],
        'verifier-text' => 'x',
        'verifier-b' => ['expiration' => $later, 'ip' => 'unknown', 'ua' => ''],
    ])],
    (object) ['user_id' => '8', 'user_login' => 'broken', 'user_email' => 'broken@example.org', 'meta_value' => 'not sessions'],
    (object) ['user_id' => '9', 'user_login' => 'plain', 'user_email' => '', 'meta_value' => serialize(['verifier-c' => ['expiration' => $later]])],
]);
$db->answer('meta_key LIKE', [
    (object) ['user_id' => '7', 'meta_key' => 'wp_capabilities', 'meta_value' => serialize(['editor' => true, 'author' => false])],
    (object) ['user_id' => '7', 'meta_key' => 'wp_3_capabilities', 'meta_value' => serialize(['author' => true])],
    (object) ['user_id' => '7', 'meta_key' => 'wp_x_capabilities', 'meta_value' => serialize(['author' => true])],
    (object) ['user_id' => '7', 'meta_key' => 'rollcall_last_seen', 'meta_value' => '1790614900'],
    (object) ['user_id' => '9', 'meta_key' => 'wp_capabilities', 'meta_value' => 'broken'],
]);
$snapshot = Rollcall_Census::snapshot();
$sessions = $snapshot['sessions'];
check('sessions are read from the session meta', true, strpos($db->matching('um.meta_key')[0], "'session_tokens'") !== false);
check('unexpired sessions with an expiry only', 3, count($sessions));
check('one session', [
    'user_id' => 7,
    'user_login' => 'j***@example.org',
    'user_email_hash' => hash_hmac('sha256', 'jdoe@example.org', 'salt-salt-salt-salt'),
    'roles_by_blog' => ['1' => ['editor'], '3' => ['author']],
    'is_super_admin' => false,
    'token_hash' => hash_hmac('sha256', 'verifier-a', ROLLCALL_INSTALL_KEY),
    'login_at' => '2026-09-28T17:00:00.000000Z',
    'expires_at' => gmdate('Y-m-d\TH:i:s', $later).'.000000Z',
    'ip' => '203.0.113.5',
    'user_agent' => str_repeat('u', 512),
    'last_seen_at' => '2026-09-28T17:01:40.000000Z',
], array_replace($sessions[0], ['roles_by_blog' => (array) $sessions[0]['roles_by_blog']]));
check('missing session details are null', [null, null, null], [$sessions[1]['login_at'], $sessions[1]['ip'], $sessions[1]['user_agent']]);
check('a user with unreadable roles on a blog lists none there', ['1' => []], (array) $sessions[2]['roles_by_blog']);
check('no email, no hash, never seen', [null, null], [$sessions[2]['user_email_hash'], $sessions[2]['last_seen_at']]);
check('extras are read once for the users found', true, strpos($db->matching('meta_key LIKE')[0], 'user_id IN (7,8,9)') !== false);
check('capability keys and last_seen', true, strpos($db->matching('meta_key LIKE')[0], "meta_key LIKE 'wp\\\\_%capabilities' OR meta_key = 'rollcall_last_seen'") !== false);

// Multisite super admins, and the cap.
WP::$multisite = true;
WP::$supers = ['jdoe@example.org'];
check('a super admin is flagged', [true, false], [Rollcall_Census::snapshot()['sessions'][0]['is_super_admin'], Rollcall_Census::snapshot()['sessions'][2]['is_super_admin']]);
$many = [];
for ($i = 0; $i < 5000; $i++) {
    $many["v{$i}"] = ['expiration' => $later];
}
$db->answer('um.meta_key', [(object) ['user_id' => '7', 'user_login' => 'a', 'user_email' => '', 'meta_value' => serialize($many)]]);
$snapshot = Rollcall_Census::snapshot();
check('5000 sessions are complete', [5000, true], [count($snapshot['sessions']), $snapshot['census']['complete']]);
$many['one-more'] = ['expiration' => $later];
$db->answer('um.meta_key', [(object) ['user_id' => '7', 'user_login' => 'a', 'user_email' => '', 'meta_value' => serialize($many)]]);
$snapshot = Rollcall_Census::snapshot();
check('past 5000 the census says it is incomplete', [5000, false], [count($snapshot['sessions']), $snapshot['census']['complete']]);

// Capability keys.
check('main site key on a multisite', 1, Rollcall_Census::blog_from_caps_key('wp_capabilities', 'wp_'));
check('subsite key', 12, Rollcall_Census::blog_from_caps_key('wp_12_capabilities', 'wp_'));
check('another prefix', null, Rollcall_Census::blog_from_caps_key('other_12_capabilities', 'wp_'));

// Roster queries.
WP::reset();
$db = $GLOBALS['wpdb'];
$db->answer('SELECT ID FROM wp_users', null);
check('a failed id query is an empty list', [], Rollcall_Roster::user_ids());
$db->answer('SELECT ID FROM wp_users', ['3', '4']);
check('user ids are numbers', [3, 4], Rollcall_Roster::user_ids());
$db->log = [];
check('no ids, no accounts and no query', [[], []], [Rollcall_Roster::accounts([0]), $db->log]);

WP::$options['rollcall_email_salt'] = 'salt-salt-salt-salt';
$db->answer('SELECT ID, user_login', [
    (object) ['ID' => '3', 'user_login' => 'jdoe', 'user_email' => 'jdoe@example.org', 'user_registered' => '2026-09-28 17:00:00', 'display_name' => 'Jordan Doe'],
    (object) ['ID' => '4', 'user_login' => 'old@example.org', 'user_email' => '', 'user_registered' => '0000-00-00 00:00:00', 'display_name' => ''],
]);
$db->answer('meta_key LIKE', [
    (object) ['user_id' => '3', 'meta_key' => 'wp_capabilities', 'meta_value' => serialize(['editor' => true, 'unknown_cap' => true])],
    (object) ['user_id' => '3', 'meta_key' => 'wp_bad_capabilities', 'meta_value' => serialize(['editor' => true])],
    (object) ['user_id' => '3', 'meta_key' => 'last_login', 'meta_value' => '1790614800'],
    (object) ['user_id' => '3', 'meta_key' => '_application_passwords', 'meta_value' => serialize([['last_used' => 1790614800]])],
    (object) ['user_id' => '4', 'meta_key' => 'wp_capabilities', 'meta_value' => 'broken'],
]);
$accounts = Rollcall_Roster::accounts([3, '4', 0]);
check('the last login and application passwords are read', true, strpos($db->matching('meta_key LIKE')[0], "meta_key IN ( 'last_login', '_application_passwords' )") !== false);
check('one account', [
    'user_id' => 3,
    'user_login' => 'jdoe',
    'display_name' => 'Jordan Doe',
    'user_email_hash' => hash_hmac('sha256', 'jdoe@example.org', 'salt-salt-salt-salt'),
    'registered_at' => '2026-09-28T17:00:00.000000Z',
    'last_login_at' => '2026-09-28T17:00:00.000000Z',
    'roles_by_blog' => ['1' => ['editor']],
    'is_super_admin' => false,
    'unfiltered_html_blogs' => [1],
    'app_passwords' => ['count' => 1, 'last_used_at' => '2026-09-28T17:00:00.000000Z'],
], array_replace($accounts[0], ['roles_by_blog' => (array) $accounts[0]['roles_by_blog']]));
check('a login that is an address is masked', 'o***@example.org', $accounts[1]['user_login']);
check('an account with nothing recorded', [null, null, null, null, [], [], ['count' => 0, 'last_used_at' => null]], [$accounts[1]['display_name'], $accounts[1]['user_email_hash'], $accounts[1]['registered_at'], $accounts[1]['last_login_at'], (array) $accounts[1]['roles_by_blog'], $accounts[1]['unfiltered_html_blogs'], $accounts[1]['app_passwords']]);
check('the ids are the ones asked for', true, strpos($db->matching('SELECT ID, user_login')[0], 'WHERE ID IN (3,4) ORDER BY ID ASC') !== false);

// Multisite: roles are not filtered by name, and only super admins have unfiltered_html.
WP::$multisite = true;
WP::$supers = ['jdoe'];
$accounts = Rollcall_Roster::accounts([3, 4]);
check('multisite roles', ['1' => ['editor', 'unknown_cap']], (array) $accounts[0]['roles_by_blog']);
check('multisite super admin', [true, [1], false, []], [$accounts[0]['is_super_admin'], $accounts[0]['unfiltered_html_blogs'], $accounts[1]['is_super_admin'], $accounts[1]['unfiltered_html_blogs']]);

// DISALLOW_UNFILTERED_HTML.
define('DISALLOW_UNFILTERED_HTML', true);
check('disallowed removes it', [], Rollcall_Roster::accounts([3])[0]['unfiltered_html_blogs']);

check('an item that is not a password record is not counted', 0, Rollcall_Roster::app_password_summary(['junk'])['count']);
check('at most 1000 pages', 1000, count(Rollcall_Roster::paginate(range(1, 1500), 1)));
check('a page size below one is one', [[1], [2]], Rollcall_Roster::paginate([1, 2], 0));

$db->answer('SELECT ID, user_login', [(object) ['ID' => '3', 'user_login' => 'jdoe', 'user_email' => '', 'user_registered' => '', 'display_name' => 'pat@example.org']]);
check('a display name that is an address is masked', 'p***@example.org', Rollcall_Roster::accounts([3])[0]['display_name']);

finish();
