<?php

/**
 * The block list: the login hooks, the stored list, and what an entry may be.
 * Matching itself is covered in run.php.
 */
require __DIR__.'/../wp.php';
require __DIR__.'/../../includes/class-collector.php';
require __DIR__.'/../../includes/class-blocklist.php';

Rollcall_Blocklist::init();
check('the hooks, with their arguments', [
    'authenticate on_authenticate_end '.PHP_INT_MAX.' 2',
    'authenticate on_authenticate_start 1 2',
    'wp_authenticate_application_password_errors on_app_password 10 1',
    'wp_authenticate_user on_authenticate_user 1 1',
], registered(Rollcall_Blocklist::class));
check('authenticate, first', true, hooked('authenticate', [Rollcall_Blocklist::class, 'on_authenticate_start'], 1));
check('before the password check', true, hooked('wp_authenticate_user', [Rollcall_Blocklist::class, 'on_authenticate_user'], 1));
check('authenticate, last', true, hooked('authenticate', [Rollcall_Blocklist::class, 'on_authenticate_end'], PHP_INT_MAX));
check('application passwords', true, hooked('wp_authenticate_application_password_errors', [Rollcall_Blocklist::class, 'on_app_password']));

check('enabled by default', true, Rollcall_Blocklist::enabled());
check('nothing stored', [[], ''], [Rollcall_Blocklist::entries(), Rollcall_Blocklist::version()]);
WP::$options['rollcall_blocklist'] = 'text';
check('a stored value that is not a list', [[], ''], [Rollcall_Blocklist::entries(), Rollcall_Blocklist::version()]);
WP::$options['rollcall_blocklist'] = ['entries' => 'text'];
check('entries that are not a list', [], Rollcall_Blocklist::entries());

// Storing a health response.
WP::reset();
check('not a list', false, Rollcall_Blocklist::store('x'));
check('no version', false, Rollcall_Blocklist::store(['entries' => []]));
$soon = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
$before = time();
check('a new version is stored', true, Rollcall_Blocklist::store(['version' => str_repeat('v', 70), 'entries' => [
    ['cidr' => '203.0.113.7', 'expires_at' => $soon],
    ['cidr' => '198.51.100.0/24', 'expires_at' => '2099-01-01T00:00:00Z'],
    ['cidr' => '203.0.0.0/16', 'expires_at' => $soon],
    ['cidr' => '203.0.113.9'],
    ['expires_at' => $soon],
    ['cidr' => '203.0.113.10', 'expires_at' => 'never'],
    'text',
]]));
check('the version is cut to 64 characters', str_repeat('v', 64), Rollcall_Blocklist::version());
$entries = Rollcall_Blocklist::entries();
check('malformed and over-wide entries are dropped', ['203.0.113.7', '198.51.100.0/24'], array_column($entries, 'cidr'));
check('expiry is a unix time', strtotime($soon), $entries[0]['expires_at']);
check('a far expiry is capped at 31 days', true, $entries[1]['expires_at'] >= $before + 31 * 86400 && $entries[1]['expires_at'] <= time() + 31 * 86400);
check('the same version is not stored again', false, Rollcall_Blocklist::store(['version' => str_repeat('v', 64), 'entries' => []]));
check('entries that are not a list store as none', [true, []], [Rollcall_Blocklist::store(['version' => '2', 'entries' => 'x']), Rollcall_Blocklist::entries()]);

$many = [];
for ($i = 0; $i < 1001; $i++) {
    $many[] = ['cidr' => '203.0.113.'.($i % 256), 'expires_at' => $soon];
}
Rollcall_Blocklist::store(['version' => '3', 'entries' => $many]);
check('at most 1000 entries', 1000, count(Rollcall_Blocklist::entries()));

// The login hooks.
Rollcall_Blocklist::store(['version' => '4', 'entries' => [['cidr' => '203.0.113.7', 'expires_at' => $soon]]]);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$refused = Rollcall_Blocklist::on_authenticate_start(null, 'jdoe');
check('a blocked address is refused', 'rollcall_blocked', $refused->get_error_code());
check('the message', '<strong>Error:</strong> Logins from your network are paused after repeated failed attempts. Contact Web Services if you need access.', $refused->get_error_message());
check('refused before the password check', 'rollcall_blocked', Rollcall_Blocklist::on_authenticate_user('user')->get_error_code());
check('refused at the end of the chain', 'rollcall_blocked', Rollcall_Blocklist::on_authenticate_end('user', 'jdoe')->get_error_code());
check('an empty login form is left alone', ['user', 'user'], [Rollcall_Blocklist::on_authenticate_start('user', ''), Rollcall_Blocklist::on_authenticate_end('user')]);

$errors = new WP_Error;
Rollcall_Blocklist::on_app_password($errors);
check('an application password is refused', ['rollcall_blocked'], $errors->get_error_codes());
Rollcall_Blocklist::on_app_password('not an error object');

$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
check('the decision holds for the rest of the request', 'rollcall_blocked', Rollcall_Blocklist::on_authenticate_user('user')->get_error_code());
check('and is made again at the next authentication', 'user', Rollcall_Blocklist::on_authenticate_start('user', 'jdoe'));
check('an allowed address passes every step', ['user', 'user'], [Rollcall_Blocklist::on_authenticate_user('user'), Rollcall_Blocklist::on_authenticate_end('user', 'jdoe')]);
$errors = new WP_Error;
Rollcall_Blocklist::on_app_password($errors);
check('and its application password', [], $errors->get_error_codes());

$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
add_filter('rollcall_blocklist_enabled', static function () {
    return false;
});
check('switched off, nothing is refused', [false, 'user'], [Rollcall_Blocklist::enabled(), Rollcall_Blocklist::on_authenticate_start('user', 'jdoe')]);

// What an entry may be.
foreach (['169.254.1.1', '0.0.0.1', '::1', 'fe80::1', '::', 'fd00::1', 'not-an-ip', '2001:db8::/63'] as $cidr) {
    check("refused: {$cidr}", false, Rollcall_Blocklist::acceptable($cidr));
}
check('a /64 is accepted', true, Rollcall_Blocklist::acceptable('2001:db8::/64'));
check('a mapped range below /96 is no range', null, Rollcall_Blocklist::parse_cidr('::ffff:203.0.113.0/95'));
check('a mapped range with a bad prefix is no range', null, Rollcall_Blocklist::parse_cidr('::ffff:203.0.113.0/x'));
check('an expired or malformed entry never blocks', false, Rollcall_Blocklist::is_blocked('203.0.113.7', ['text', ['cidr' => '203.0.113.7', 'expires_at' => 10]], 10));

finish();
