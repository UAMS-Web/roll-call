<?php

/**
 * The collector's hooks: which event each handler queues, and what it carries.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-queue', 'class-collector'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

class WP_User
{
    public $ID = 0;

    public $user_login = '';

    public $user_email = '';

    public $roles = [];

    public function exists()
    {
        return $this->ID > 0;
    }

    /* The three below change and announce roles as core's do, in core's order. */

    public function add_role($role)
    {
        if (in_array($role, $this->roles, true)) {
            return;
        }
        $this->roles[] = $role;
        do_action('add_user_role', $this->ID, $role);
    }

    public function remove_role($role)
    {
        if (! in_array($role, $this->roles, true)) {
            return;
        }
        $this->roles = array_values(array_diff($this->roles, [$role]));
        do_action('remove_user_role', $this->ID, $role);
    }

    public function set_role($role)
    {
        $old_roles = $this->roles;
        $this->roles = $role ? [$role] : [];
        foreach (array_diff($old_roles, [$role]) as $old_role) {
            do_action('remove_user_role', $this->ID, $old_role);
        }
        if ($role && ! in_array($role, $old_roles, true)) {
            do_action('add_user_role', $this->ID, $role);
        }
        do_action('set_user_role', $this->ID, $role, $old_roles);
    }
}

function wp_get_session_token()
{
    return isset($GLOBALS['session_token']) ? $GLOBALS['session_token'] : '';
}

function current_user_can($cap, ...$args)
{
    $GLOBALS['asked'] = [$cap, $args];

    return ! empty($GLOBALS['can']);
}

function wp_verify_nonce($nonce, $action)
{
    return $nonce === 'nonce-for-'.$action ? 1 : false;
}

function person($id, $login, array $roles = ['editor'], $email = null)
{
    $user = new WP_User;
    $user->ID = $id;
    $user->user_login = $login;
    $user->user_email = $email === null ? $login.'@example.org' : $email;
    $user->roles = $roles;
    WP::$users[$id] = $user;

    return $user;
}

/** Events queued since the last call, as [event, class] pairs decoded. */
function taken()
{
    $db = $GLOBALS['wpdb'];
    $events = [];
    foreach ($db->inserts as [, $data]) {
        $events[] = json_decode($data['payload'], true) + ['class' => $data['event_class']];
    }
    $db->inserts = [];

    return $events;
}

/** The single event queued since the last call. */
function one()
{
    $events = taken();
    if (count($events) !== 1) {
        check('one event is queued', 1, count($events));

        return [];
    }

    return $events[0];
}

function pick(array $event, array $keys)
{
    return array_map(static function ($key) use ($event) {
        return isset($event[$key]) ? $event[$key] : null;
    }, array_combine($keys, $keys));
}

const SALT = 'salt-salt-salt-salt';

function fresh()
{
    WP::reset();
    Rollcall_Settings::reset_classes_cache();
    WP::$options['rollcall_email_salt'] = SALT;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    $_SERVER['HTTP_USER_AGENT'] = 'Example Browser';
    $_POST = [];
}

// Registrations.
Rollcall_Collector::init();
$hooks = [
    ['set_logged_in_cookie', 'capture_login_token', 10, 6],
    ['wp_login', 'on_login', 10, 2],
    ['wp_login_failed', 'on_login_failed', 10, 2],
    ['clear_auth_cookie', 'capture_logout_token', 0, 0],
    ['wp_logout', 'on_logout', 10, 1],
    ['auth_cookie_expired', 'on_cookie_expired', 10, 1],
    ['auth_cookie_bad_hash', 'on_cookie_bad_hash', 10, 1],
    ['retrieve_password', 'on_retrieve_password', 10, 1],
    ['password_reset', 'on_password_reset', 10, 1],
    ['after_password_reset', 'on_after_password_reset', 10, 1],
    ['wp_set_password', 'on_set_password', 10, 2],
    ['authenticate', 'start_authenticating', -1000, 1],
    ['authenticate', 'stop_authenticating', PHP_INT_MAX, 1],
    ['wp_create_application_password', 'on_app_password_created', 10, 2],
    ['wp_delete_application_password', 'on_app_password_deleted', 10, 2],
    ['application_password_did_authenticate', 'on_app_password_used', 10, 2],
    ['wp_ajax_destroy_sessions', 'on_destroy_sessions', 1, 0],
    ['wp_pre_insert_user_data', 'flag_user_creation', 10, 2],
    ['user_register', 'on_user_register', 10, 1],
    ['deleted_user', 'on_deleted_user', 10, 3],
    ['set_user_role', 'on_set_user_role', 10, 3],
    ['add_user_role', 'on_add_user_role', 10, 2],
    ['remove_user_role', 'on_remove_user_role', 10, 2],
    ['profile_update', 'on_profile_update', 10, 2],
    ['add_user_to_blog', 'on_add_user_to_blog', 10, 3],
    ['remove_user_from_blog', 'on_remove_user_from_blog', 10, 2],
    ['granted_super_admin', 'on_granted_super_admin', 10, 1],
    ['revoked_super_admin', 'on_revoked_super_admin', 10, 1],
];
foreach ($hooks as [$hook, $method, $priority, $args]) {
    $found = false;
    foreach (isset(WP::$hooks[$hook][$priority]) ? WP::$hooks[$hook][$priority] : [] as $entry) {
        $found = $found || $entry === [[Rollcall_Collector::class, $method], $args];
    }
    check("{$hook} calls {$method} with {$args} arguments", true, $found);
}

// The event envelope.
fresh();
$user = person(7, 'jdoe');
WP::$blog_id = 3;
check('a recorded event reports true', true, Rollcall_Collector::record('x.happened', 'identity', 7));
$event = one();
check('envelope', [
    'blog_id' => 3,
    'event' => 'x.happened',
    'user_id' => 7,
    'user_login' => 'jdoe',
    'user_email_hash' => hash_hmac('sha256', 'jdoe@example.org', SALT),
    'roles' => ['editor'],
    'ip' => '203.0.113.5',
    'user_agent' => 'Example Browser',
    'actor_id' => null,
    'object_type' => null,
    'object_id' => null,
    'object_label' => null,
    'meta' => [],
    'class' => 'identity',
], array_diff_key($event, array_flip(['event_id', 'occurred_at', 'request_id'])));
check('request id', 1, preg_match('/^[0-9a-f]{16}$/', $event['request_id']));
$first_request = $event['request_id'];
check('the recorded action carries the event and class', ['x.happened', 'identity'], [WP::$fired['rollcall_event_recorded'][0][0]['event'], WP::$fired['rollcall_event_recorded'][0][1]]);

WP::$current_user = 9;
Rollcall_Collector::record('x', 'identity', $user);
$event = one();
check('someone else acting is the actor, and the request id is shared', [9, $first_request], [$event['actor_id'], $event['request_id']]);
WP::$current_user = 7;
Rollcall_Collector::record('x', 'identity', $user);
check('acting on oneself names no actor', null, one()['actor_id']);

$_SERVER['HTTP_USER_AGENT'] = '';
unset($_SERVER['REMOTE_ADDR']);
Rollcall_Collector::record('x', 'identity', 404, ['object_type' => str_repeat('t', 40), 'object_id' => str_repeat('i', 80), 'object_label' => '<b>'.str_repeat('l', 300).'</b>', 'request_id' => str_repeat('r', 80), 'user_agent' => null, 'blog_id' => '5', 'event_id' => 'given', 'occurred_at' => 'then']);
$event = one();
check('an unknown user is no user', [null, null, null, []], [$event['user_id'], $event['user_login'], $event['user_email_hash'], $event['roles']]);
check('no request address or agent', [null, null], [$event['ip'], $event['user_agent']]);
check('fields are cut to length and tags removed', [32, 64, str_repeat('l', 255), 64], [strlen($event['object_type']), strlen($event['object_id']), $event['object_label'], strlen($event['request_id'])]);
check('given fields are used', [5, 'given', 'then'], [$event['blog_id'], $event['event_id'], $event['occurred_at']]);
Rollcall_Collector::record('x', 'identity', new WP_User);
check('a user object that does not exist is no user', null, one()['user_id']);

$GLOBALS['wpdb']->insert_result = false;
check('a failed insert reports false', false, Rollcall_Collector::record('x', 'identity', null));
check('and announces nothing', false, isset(WP::$fired['rollcall_event_recorded'][5]));

fresh();
WP::$options['rollcall_disabled_classes'] = ['content'];
check('a class that is off records nothing', [false, []], [Rollcall_Collector::record('x', 'content', null), taken()]);

add_action('rollcall_event_recorded', static function () {
    $GLOBALS['inner'][] = Rollcall_Collector::record('inner', 'identity', null);
    throw new RuntimeException('listener');
});
fresh();
$GLOBALS['inner'] = [];
check('a listener that throws does not break recording', true, Rollcall_Collector::record('outer', 'identity', null));
check('a listener cannot record', [[false], 1], [$GLOBALS['inner'], count(taken())]);
check('and recording works again afterward', true, Rollcall_Collector::record('again', 'identity', null));
unset(WP::$hooks['rollcall_event_recorded']);

fresh();
// 0x7F is one byte as JSON and its replacement is three, so the hub would measure more than the agent did.
Rollcall_Collector::record('x', 'identity', null, ['meta' => ['name' => str_repeat("\x7F", 2000)]]);
check('meta is measured with its control characters replaced', ['truncated' => true], one()['meta']);
Rollcall_Collector::record('x', 'identity', null, ['meta' => ['name' => "a\x01", "pass\x01" => 'kept']]);
check('and queued that way', ['name' => "a\u{FFFD}", "pass\u{FFFD}" => 'kept'], one()['meta']);

// Login and logout.
fresh();
$user = person(7, 'jdoe');
WP::$current_user = 9;
Rollcall_Collector::capture_login_token('cookie', 0, 1790614800, 7, 'logged_in', 'token-one');
Rollcall_Collector::on_login('jdoe', $user);
$event = one();
$session = hash_hmac('sha256', hash('sha256', 'token-one'), ROLLCALL_INSTALL_KEY);
check('login', ['login.success', 'authentication', 7, null], [$event['event'], $event['class'], $event['user_id'], $event['actor_id']]);
check('login carries the session hash and expiry', ['session' => $session, 'expires_at' => '2026-09-28T17:00:00.000000Z'], $event['meta']);
Rollcall_Collector::capture_login_token('cookie', 0, 0, 7, 'logged_in', '');
Rollcall_Collector::on_login('jdoe', $user);
check('without a token or expiry, no meta', [], one()['meta']);

$GLOBALS['session_token'] = 'token-two';
Rollcall_Collector::capture_logout_token();
$GLOBALS['session_token'] = '';
Rollcall_Collector::on_logout(7);
$event = one();
check('logout hashes the token seen before the cookie was cleared', ['logout', null, ['session' => hash_hmac('sha256', hash('sha256', 'token-two'), ROLLCALL_INSTALL_KEY)]], [$event['event'], $event['actor_id'], $event['meta']]);
Rollcall_Collector::on_logout(7);
check('the captured token is used once', [], one()['meta']);
$GLOBALS['session_token'] = 'token-three';
Rollcall_Collector::on_logout(7);
check('or the current token is read', ['session' => hash_hmac('sha256', hash('sha256', 'token-three'), ROLLCALL_INSTALL_KEY)], one()['meta']);
Rollcall_Collector::on_logout();
check('logout of nobody', null, one()['user_id']);
$GLOBALS['session_token'] = '';

// Failed logins.
fresh();
person(7, 'jdoe');
Rollcall_Collector::on_login_failed('jdoe', new WP_Error('incorrect_password', 'no'));
$event = one();
check('a known user fails', ['login.failed', 7, 'jdoe', ['username' => 'jdoe', 'username_hash' => null, 'username_exists' => true, 'reason' => 'incorrect_password']], [$event['event'], $event['user_id'], $event['user_login'], $event['meta']]);
Rollcall_Collector::on_login_failed('jdoe@example.org');
$event = one();
check('by email, the address in meta is masked', [7, 'j***@example.org', null], [$event['user_id'], $event['meta']['username'], $event['meta']['reason']]);
check('no full address anywhere in the event', false, strpos(json_encode($event), 'jdoe@example.org') !== false);
Rollcall_Collector::on_login_failed('Hunter2!', 'not an error');
$event = one();
$hash = hash_hmac('sha256', 'hunter2!', SALT);
$shown = 'unknown-'.substr($hash, 0, 4);
check('an unknown name is not sent', [null, $shown, ['username' => $shown, 'username_hash' => null, 'username_exists' => false, 'reason' => null]], [$event['user_id'], $event['user_login'], $event['meta']]);
Rollcall_Collector::on_login_failed('');
check('an empty name', '', one()['meta']['username']);

// Cookie failures.
fresh();
person(7, 'jdoe');
Rollcall_Collector::on_cookie_expired('not an array');
Rollcall_Collector::on_cookie_expired(['username' => '']);
Rollcall_Collector::on_cookie_bad_hash(['username' => 'nobody']);
check('a cookie for no known user is not recorded', [], taken());
Rollcall_Collector::on_cookie_expired(['username' => 'jdoe', 'scheme' => 'logged_in', 'expiration' => '1790614800', 'token' => 'token-one']);
$event = one();
check('expired cookie', ['auth.cookie_expired', 7, null, ['scheme' => 'logged_in', 'expired_at' => '2026-09-28T17:00:00.000000Z', 'session' => $session]], [$event['event'], $event['user_id'], $event['actor_id'], $event['meta']]);
Rollcall_Collector::on_cookie_bad_hash(['username' => 'jdoe', 'expiration' => 'x']);
$event = one();
check('bad hash', ['auth.cookie_bad_hash', ['scheme' => null]], [$event['event'], $event['meta']]);

// Passwords.
fresh();
person(7, 'jdoe');
Rollcall_Collector::on_retrieve_password('jdoe');
$event = one();
check('reset requested', ['password.reset_requested', 7, 'jdoe'], [$event['event'], $event['user_id'], $event['user_login']]);
Rollcall_Collector::on_retrieve_password('gone@example.org');
$event = one();
check('reset requested for nobody', [null, 'g***@example.org'], [$event['user_id'], $event['user_login']]);

Rollcall_Collector::on_set_password('never read', 7);
$event = one();
check('changed by the system', ['password.changed', ['via' => 'system']], [$event['event'], $event['meta']]);
WP::$current_user = 7;
Rollcall_Collector::on_set_password('never read', '7');
check('changed by oneself', ['via' => 'self'], one()['meta']);
WP::$current_user = 9;
Rollcall_Collector::on_set_password('never read', 7);
check('changed by an administrator', ['via' => 'admin'], one()['meta']);
Rollcall_Collector::on_password_reset(null);
Rollcall_Collector::on_set_password('never read', 7);
check('changed by a reset', ['via' => 'reset'], one()['meta']);
Rollcall_Collector::on_after_password_reset(null);
Rollcall_Collector::on_set_password('never read', 7);
check('the reset flag clears', ['via' => 'admin'], one()['meta']);
check('start passes the value through', 'u', Rollcall_Collector::start_authenticating('u'));
Rollcall_Collector::on_set_password('never read', 7);
check('a rehash during authentication is not a change', [], taken());
check('stop passes through too', 'u', Rollcall_Collector::stop_authenticating('u'));
Rollcall_Collector::on_set_password('never read', 7);
check('after authentication, changes count again', 1, count(taken()));

// Application passwords.
fresh();
$user = person(7, 'jdoe');
WP::$current_user = 9;
$item = ['uuid' => 'u-1', 'name' => 'Deploy', 'password' => 'never read'];
Rollcall_Collector::on_app_password_created(7, $item);
$event = one();
check('application password created', ['app_password.created', 'app_password', 'u-1', 'Deploy', 9], [$event['event'], $event['object_type'], $event['object_id'], $event['object_label'], $event['actor_id']]);
check('the secret is not queued', false, strpos(json_encode($event), 'never read') !== false);
Rollcall_Collector::on_app_password_deleted(7, 'not an item');
$event = one();
check('application password deleted', ['app_password.deleted', null, null], [$event['event'], $event['object_id'], $event['object_label']]);
Rollcall_Collector::on_app_password_used($user, $item);
$event = one();
check('application password used', ['app_password.used', null, 7], [$event['event'], $event['actor_id'], $event['user_id']]);

// Log out everywhere.
fresh();
person(7, 'jdoe');
$GLOBALS['can'] = true;
WP::$current_user = 7;
Rollcall_Collector::on_destroy_sessions();
$_POST = ['user_id' => '99', 'nonce' => 'nonce-for-update-user_99'];
Rollcall_Collector::on_destroy_sessions();
$_POST = ['user_id' => '7', 'nonce' => 'wrong'];
Rollcall_Collector::on_destroy_sessions();
$GLOBALS['can'] = false;
$_POST = ['user_id' => '7', 'nonce' => 'nonce-for-update-user_7'];
Rollcall_Collector::on_destroy_sessions();
check('a request core would refuse is not recorded', [], taken());
check('the capability asked is to edit that user', ['edit_user', [7]], $GLOBALS['asked']);
$GLOBALS['can'] = true;
Rollcall_Collector::on_destroy_sessions();
$event = one();
check('own other sessions', ['session.destroyed_others', 7, ['scope' => 'others']], [$event['event'], $event['user_id'], $event['meta']]);
WP::$current_user = 9;
Rollcall_Collector::on_destroy_sessions();
check('all of another user\'s sessions', ['scope' => 'all'], one()['meta']);

// Identity.
fresh();
$user = person(7, 'jdoe');
check('creation data passes through', ['d' => 1], Rollcall_Collector::flag_user_creation(['d' => 1], false));
Rollcall_Collector::on_set_password('never read', 7);
Rollcall_Collector::on_set_user_role(7, 'editor', []);
check('while a user is created, password and role hooks are silent', [], taken());
Rollcall_Collector::on_user_register(7);
$event = one();
check('user created', ['user.created', 'identity', 7], [$event['event'], $event['class'], $event['user_id']]);
Rollcall_Collector::flag_user_creation([], true);
Rollcall_Collector::on_set_user_role(7, 'editor', ['x' => 'author']);
$event = one();
check('role changed', ['user.role_changed', ['from' => ['author'], 'to' => ['editor']]], [$event['event'], $event['meta']]);
Rollcall_Collector::on_set_user_role(7, '', ['editor']);
check('role removed', ['from' => ['editor'], 'to' => []], one()['meta']);
Rollcall_Collector::on_set_user_role(7, 'editor', ['editor']);
Rollcall_Collector::on_set_user_role(7, '', []);
check('no change, no event', [], taken());

// Roles as core changes them: set_role() announces each removal and addition before itself.
function role_changes()
{
    return array_map(function ($event) {
        return [$event['event'], $event['meta']['from'], $event['meta']['to'], $event['roles'], $event['blog_id']];
    }, taken());
}
$changed = function ($from, $to, $blog = 1) {
    return ['user.role_changed', $from, $to, $to, $blog];
};
$member = person(12, 'pat', ['subscriber']);
$member->set_role('editor');
check('a role set is one event', [$changed(['subscriber'], ['editor'])], role_changes());
$member = person(11, 'alex', ['editor']);
$member->add_role('administrator');
check('a role added to the ones held is recorded', [$changed(['editor'], ['editor', 'administrator'])], role_changes());
$member->add_role('administrator');
check('a role already held is not', [], role_changes());
$member = person(24, 'bo', ['administrator', 'editor']);
$member->remove_role('editor');
check('a role taken away is recorded', [$changed(['administrator', 'editor'], ['administrator'])], role_changes());
$member->remove_role('editor');
check('a role not held is not', [], role_changes());

// The REST API clears a user's roles and adds them back one at a time.
$member = person(13, 'lee', ['administrator']);
$member->set_role('');
$member->add_role('editor');
$member->add_role('administrator');
check('roles cleared and given back are not a promotion', [$changed(['administrator'], []), $changed(['administrator'], ['editor']), $changed(['editor', 'administrator'], ['editor', 'administrator'])], role_changes());
// A plugin that gives a user every role again, the first with set_role().
$member = person(20, 'ray', ['editor', 'administrator']);
$member->set_role('editor');
$member->add_role('administrator');
check('nor are roles set again, one then the rest', [$changed(['editor', 'administrator'], ['editor']), $changed(['editor', 'administrator'], ['editor', 'administrator'])], role_changes());
$member = person(21, 'uma', ['editor']);
$member->set_role('administrator');
$member->add_role('author');
check('a promotion is one promotion, whatever is added after it', [$changed(['editor'], ['administrator']), $changed(['administrator', 'editor'], ['administrator', 'author'])], role_changes());
$member = person(22, 'ivy', ['editor', 'administrator']);
$member->remove_role('administrator');
$member->add_role('administrator');
check('nor is a role taken and given back', [$changed(['editor', 'administrator'], ['editor']), $changed(['editor', 'administrator'], ['editor', 'administrator'])], role_changes());
$member = person(23, 'jan', ['editor', 'administrator']);
$member->remove_role('editor');
$member->remove_role('administrator');
$member->add_role('editor');
check('what was held is what was held before the first of them', [$changed(['administrator', 'editor'], ['administrator']), $changed(['administrator'], []), $changed(['administrator', 'editor'], ['editor'])], role_changes());
$member = person(14, 'sam', ['administrator']);
$member->set_role('');
role_changes();
WP::$blog_id = 2;
$member->add_role('administrator');
check('what was held on one site says nothing of another', [$changed([], ['administrator'], 2)], role_changes());
WP::$blog_id = 1;
$other = person(15, 'kim', ['editor']);
$other->add_role('administrator');
check('what one person held says nothing of another', [$changed(['editor'], ['administrator', 'editor'])], array_map(function ($row) {
    sort($row[2]);
    sort($row[3]);

    return $row;
}, role_changes()));

// A plugin that gives a second role while another is being set.
$member = person(16, 'max', ['subscriber']);
$give = function ($user_id, $role) use ($member) {
    if ($role === 'editor') {
        $member->add_role('administrator');
    }
};
add_action('set_user_role', $give, 5, 2);
$member->set_role('editor');
check('a role added inside a role set is recorded', true, in_array(['editor', 'administrator'], array_column(role_changes(), 2), true));
unset(WP::$hooks['set_user_role'][5]);

// A role core does not know is not in the roles a user has.
person(17, 'ash', ['editor']);
Rollcall_Collector::on_add_user_role(17, 'not_a_role');
check('a role that did not take is not recorded', [], role_changes());
Rollcall_Collector::on_add_user_role(99, 'administrator');
Rollcall_Collector::on_remove_user_role(99, 'administrator');
check('nor one for no user', [], role_changes());

// A creation reports the roles it ends with, so nothing inside it is recorded.
$member = person(18, 'new', []);
Rollcall_Collector::flag_user_creation([], false);
$member->set_role('subscriber');
$member->add_role('administrator');
check('roles given while a user is created are silent', [], taken());
Rollcall_Collector::on_user_register(18);
check('the creation carries them', ['user.created', ['subscriber', 'administrator']], [($event = one())['event'], $event['roles']]);

// The REST API creates a user with no role, then adds each.
$member = person(19, 'rest', []);
Rollcall_Collector::flag_user_creation([], false);
$member->set_role('');
Rollcall_Collector::on_user_register(19);
$member->add_role('administrator');
$events = taken();
check('a role added to a user just created is recorded', [['user.created', []], ['user.role_changed', ['from' => [], 'to' => ['administrator']]]], [[$events[0]['event'], $events[0]['roles']], [$events[1]['event'], $events[1]['meta']]]);

Rollcall_Collector::on_deleted_user(7, '3', $user);
$event = one();
check('user deleted', ['user.deleted', 7, null, ['reassign_to' => 3]], [$event['event'], $event['user_id'], $event['object_type'], $event['meta']]);
Rollcall_Collector::on_deleted_user('8');
$event = one();
check('user deleted without the object', [null, 'user', '8', ['reassign_to' => null]], [$event['user_id'], $event['object_type'], $event['object_id'], $event['meta']]);

// A network: wp_delete_user() leaves the account, wpmu_delete_user() does not.
WP::$multisite = true;
Rollcall_Collector::on_deleted_user('7', null, $user);
check('removed from one site of a network: no deletion', [], taken());
Rollcall_Collector::on_deleted_user(8, null, null);
check('deleted from the network', ['user.deleted', '8'], [($event = one())['event'], $event['object_id']]);
WP::$multisite = false;

$old = clone $user;
$old->user_email = ' JDOE@example.org ';
Rollcall_Collector::on_profile_update(7, $old);
Rollcall_Collector::on_profile_update(7, 'not a user');
Rollcall_Collector::on_profile_update(99, $old);
check('same address, no object, or no user: nothing', [], taken());
$old->user_email = 'old@example.org';
Rollcall_Collector::on_profile_update(7, $old);
$event = one();
check('email changed carries hashes only', ['user.email_changed', ['old_hash' => hash_hmac('sha256', 'old@example.org', SALT), 'new_hash' => hash_hmac('sha256', 'jdoe@example.org', SALT)]], [$event['event'], $event['meta']]);

Rollcall_Collector::on_add_user_to_blog(7, 'author', '4');
$event = one();
check('added to a site', ['user.added_to_site', 4, ['author'], ['role' => 'author']], [$event['event'], $event['blog_id'], $event['roles'], $event['meta']]);
Rollcall_Collector::on_remove_user_from_blog(7, '4');
$event = one();
check('removed from a site', ['user.removed_from_site', 4, []], [$event['event'], $event['blog_id'], $event['roles']]);
Rollcall_Collector::on_granted_super_admin(7);
check('super admin granted', 'superadmin.granted', one()['event']);
Rollcall_Collector::on_revoked_super_admin(7);
check('super admin revoked', 'superadmin.revoked', one()['event']);

// What a caller puts in meta is cleaned on the way to the queue.
taken();
Rollcall_Collector::record('example.event', 'authentication', null, ['actor_id' => null, 'meta' => ['password' => 'never sent', 'email' => 'pat@example.org', 'nested' => ['token' => 'never sent', 'kept' => 1]]]);
check('forbidden keys never reach the queue', ['nested' => ['kept' => 1]], one()['meta']);
Rollcall_Collector::record('example.event', 'authentication', null, ['actor_id' => null, 'meta' => ['big' => str_repeat('x', 5000)]]);
check('meta over the size limit is replaced', ['truncated' => true], one()['meta']);

// A site behind a proxy supplies the client address.
add_filter('rollcall_client_ip', static function ($ip) {
    return $ip === '203.0.113.5' ? '198.51.100.9' : $ip;
});
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
Rollcall_Collector::record('example.event', 'authentication', null, ['actor_id' => null]);
check('the filtered address is recorded', '198.51.100.9', one()['ip']);

// User Switching.
require __DIR__.'/../../includes/integrations/user-switching.php';
fresh();
Rollcall_User_Switching::init();
check('the User Switching hooks, with their arguments', [
    'switch_to_user' => [10 => [[['Rollcall_User_Switching', 'on_switch_to'], 3]]],
    'switch_back_user' => [10 => [[['Rollcall_User_Switching', 'on_switch_back'], 3]]],
    'switch_off_user' => [10 => [[['Rollcall_User_Switching', 'on_switch_off'], 2]]],
], array_intersect_key(WP::$hooks, array_flip(['switch_to_user', 'switch_back_user', 'switch_off_user'])));
$admin = person(9, 'admin1', ['administrator']);
$user = person(7, 'jdoe');
WP::$current_user = 7;
// As User Switching 1.12.2 does it: wp_set_auth_cookie() creates the session, then the action passes ''.
Rollcall_Collector::capture_login_token('cookie', 0, 0, 7, 'logged_in', 'token-new');
Rollcall_User_Switching::on_switch_to(7, 9, '', 'token-old');
$event = one();
check('a switch to another user names both and hashes the session its cookie set', ['session.switched_to', 'authentication', 7, 'jdoe', 9, ['session' => hash_hmac('sha256', hash('sha256', 'token-new'), ROLLCALL_INSTALL_KEY)]], [$event['event'], $event['class'], $event['user_id'], $event['user_login'], $event['actor_id'], $event['meta']]);
check('the switch takes the cookie token, so a later login cannot reuse it', '', Rollcall_Collector::take_cookie_token());
Rollcall_User_Switching::on_switch_to(7, 9, '', 'token-old');
check('a switch that set no cookie has no session', [], one()['meta']);
WP::$current_user = 9;
Rollcall_Collector::capture_login_token('cookie', 0, 0, 9, 'logged_in', 'token-back');
Rollcall_User_Switching::on_switch_back(9, 7, 'token-back', 'token-new');
$event = one();
check('a switch back', ['session.switched_back', 9, 7, ['session' => hash_hmac('sha256', hash('sha256', 'token-back'), ROLLCALL_INSTALL_KEY)]], [$event['event'], $event['user_id'], $event['actor_id'], $event['meta']]);
check('a switch back takes the cookie token too', '', Rollcall_Collector::take_cookie_token());
Rollcall_Collector::capture_login_token('cookie', 0, 0, 9, 'logged_in', 'token-fresh');
Rollcall_User_Switching::on_switch_back(9, false, '', '');
$event = one();
check('a switch back after a switch off has no account left and hashes the fresh session', ['session.switched_back', 9, null, ['session' => hash_hmac('sha256', hash('sha256', 'token-fresh'), ROLLCALL_INSTALL_KEY)]], [$event['event'], $event['user_id'], $event['actor_id'], $event['meta']]);
Rollcall_User_Switching::on_switch_back(9, false, '', '');
check('a switch back with no token and no cookie has no session', [], one()['meta']);
WP::$current_user = 0;
Rollcall_User_Switching::on_switch_off(9, 'token-back');
$event = one();
check('a switch off', ['session.switched_off', 9, 9, ['session' => hash_hmac('sha256', hash('sha256', 'token-back'), ROLLCALL_INSTALL_KEY)]], [$event['event'], $event['user_id'], $event['actor_id'], $event['meta']]);
check('no token leaves the agent in the clear', false, strpos(json_encode($GLOBALS['wpdb']->inserts), 'token-'));

// XML-RPC sign-ins. Last, because XMLRPC_REQUEST cannot be undefined once it is defined.
fresh();
$user = person(7, 'jdoe');
Rollcall_Collector::start_authenticating(null);
check('outside XML-RPC, authenticating a user records nothing: wp_login does', [$user, []], [Rollcall_Collector::stop_authenticating($user), taken()]);
define('XMLRPC_REQUEST', true);
Rollcall_Collector::start_authenticating(null);
check('an XML-RPC sign-in with a password passes the user through', $user, Rollcall_Collector::stop_authenticating($user));
$event = one();
check('and is a login over XML-RPC', ['login.success', 'authentication', 7, null, ['via' => 'xmlrpc']], [$event['event'], $event['class'], $event['user_id'], $event['actor_id'], $event['meta']]);
Rollcall_Collector::start_authenticating(null);
Rollcall_Collector::stop_authenticating($user);
check('a second sign-in for the same user in one request is not a second login', [], taken());
$other = person(8, 'asmith');
Rollcall_Collector::start_authenticating(null);
Rollcall_Collector::on_app_password_used($other, ['uuid' => 'u-2', 'name' => 'Phone']);
Rollcall_Collector::stop_authenticating($other);
check('an application password sign-in is only app_password.used', ['app_password.used'], array_column(taken(), 'event'));
Rollcall_Collector::start_authenticating(null);
Rollcall_Collector::stop_authenticating($other);
check('the application password flag lasts one pass', ['login.success'], array_column(taken(), 'event'));
Rollcall_Collector::start_authenticating(null);
$error = new WP_Error('incorrect_password', 'no');
check('a failure passes through and records nothing here', [$error, []], [Rollcall_Collector::stop_authenticating($error), taken()]);

finish();
