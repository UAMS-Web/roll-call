<?php

/**
 * The shipper: cron entry points, the lock, the sequence and backoff rules, and each stream.
 * The first checks run before the hub constants exist; the rest after.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-collector', 'class-queue', 'class-census', 'class-roster', 'class-blocklist', 'class-shipper', 'integrations/uamswp-mcp'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}

function wp_roles()
{
    return (object) ['roles' => ['editor' => ['capabilities' => ['unfiltered_html' => true]]]];
}

/** A fresh install: no options, no statements, no requests. */
function fresh()
{
    WP::reset();
    Rollcall_Settings::reset_classes_cache();

    return $GLOBALS['wpdb'];
}

/** A queue row. */
function row($id, array $event = [])
{
    return (object) ['id' => (string) $id, 'event_class' => 'content', 'attempts' => '0', 'payload' => json_encode($event + ['event' => 'post.updated', 'user_id' => null, 'user_email_hash' => null, 'meta' => ['n' => $id]])];
}

/** Answers the queue's fetch with each list in turn, then with nothing. */
function queued($db, array ...$batches)
{
    $db->answer('SELECT id, event_class, payload', static function () use (&$batches) {
        return $batches ? array_shift($batches) : [];
    });
}

function option($name, $fallback = null)
{
    return array_key_exists($name, WP::$options) ? WP::$options[$name] : $fallback;
}

Rollcall_Shipper::init();
check('the four cron hooks, and nothing else', [
    'rollcall_cron_census cron_census 10 1',
    'rollcall_cron_health cron_health 10 1',
    'rollcall_cron_roster cron_roster 10 1',
    'rollcall_cron_ship cron_ship 10 1',
], registered(Rollcall_Shipper::class));
foreach (['ship', 'census', 'health', 'roster'] as $job) {
    check("{$job} cron is registered", true, hooked("rollcall_cron_{$job}", [Rollcall_Shipper::class, "cron_{$job}"]));
}

// Without the hub constants: the cap rules run, and nothing leaves the site.
$db = fresh();
queued($db, [row(1)]);
Rollcall_Shipper::cron_ship();
check('unconfigured: the queue is still pruned', true, count($db->matching('DELETE FROM wp_rollcall_queue')) > 0);
check('unconfigured: the lock is released', 1, count($db->matching('RELEASE_LOCK')));
check('unconfigured: nothing is read to ship', [], $db->matching('SELECT id, event_class, payload'));
Rollcall_Shipper::cron_census();
Rollcall_Shipper::cron_health();
Rollcall_Shipper::cron_roster();
check('unconfigured: no request is sent', [], WP::$requests);
check('unconfigured: the other jobs take no lock', 1, count($db->matching('GET_LOCK')));

define('ROLLCALL_HUB_URL', 'https://hub.example.org/');
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

// The lock.
$db = fresh();
check('the lock is taken', true, Rollcall_Shipper::lock());
$name = 'rollcall_'.substr(md5('rollcall_test|wp_'), 0, 16);
check('the lock name is per database and prefix, and does not wait', ["SELECT GET_LOCK('{$name}', 0)"], $db->log);
Rollcall_Shipper::unlock();
check('the same name is released', "SELECT RELEASE_LOCK('{$name}')", end($db->log));
$db->answer('GET_LOCK', '0');
check('a held lock is not taken', false, Rollcall_Shipper::lock());
$db->log = [];
queued($db, [row(1)]);
Rollcall_Shipper::cron_ship();
Rollcall_Shipper::cron_census();
Rollcall_Shipper::cron_health();
Rollcall_Shipper::cron_roster();
check('with the lock held, no job sends', [], WP::$requests);
check('with the lock held, nothing is pruned or released', [], array_merge($db->matching('DELETE'), $db->matching('RELEASE_LOCK')));

// A subsite of a multisite does none of it.
$db = fresh();
WP::$multisite = true;
WP::$main_site = false;
Rollcall_Shipper::cron_ship();
Rollcall_Shipper::cron_census();
Rollcall_Shipper::cron_health();
Rollcall_Shipper::cron_roster();
check('a subsite runs nothing', [], $db->log);

// Backoff.
fresh();
check('no backoff by default', false, Rollcall_Shipper::in_backoff());
WP::$options['rollcall_backoff_until'] = time() + 30;
check('a future time is backoff', true, Rollcall_Shipper::in_backoff());
WP::$options['rollcall_backoff_until'] = time() - 1;
check('a past time is not', false, Rollcall_Shipper::in_backoff());
check('no failures counts as the first', 60, Rollcall_Shipper::backoff_delay(0));
check('the seventh failure waits an hour', 3600, Rollcall_Shipper::backoff_delay(7));

// An empty queue.
$db = fresh();
check('nothing to ship', ['ok' => true, 'outcome' => 'empty', 'code' => 0, 'count' => 0, 'batch_id' => '', 'census_wanted' => false, 'stop' => false], Rollcall_Shipper::ship_events_once());
check('nothing is sent', [], WP::$requests);
check('the default batch is 500', true, substr($db->log[0], -9) === 'LIMIT 500');

foreach ([10 => 25, 9999 => 500, 100 => 100] as $stored => $used) {
    $db = fresh();
    WP::$options['rollcall_batch_size'] = $stored;
    Rollcall_Shipper::ship_events_once();
    check("a stored batch size of {$stored} fetches {$used}", "SELECT id, event_class, payload, attempts FROM wp_rollcall_queue ORDER BY id ASC LIMIT {$used}", $db->log[0]);
}

// Rows that cannot be read are removed.
$db = fresh();
queued($db, [(object) ['id' => '4', 'payload' => '{'], (object) ['id' => '5', 'payload' => '"text"']]);
$result = Rollcall_Shipper::ship_events_once();
check('unreadable rows are discarded', ['discarded', 2, true], [$result['outcome'], $result['count'], $result['ok']]);
check('and deleted', ['DELETE FROM wp_rollcall_queue WHERE id IN (4,5)'], $db->matching('DELETE'));
check('without a request', [], WP::$requests);

// An accepted batch.
$db = fresh();
WP::user(7, 'jdoe');
WP::$options += ['rollcall_email_salt' => 'salt-salt-salt-salt', 'rollcall_seq_events' => 41, 'rollcall_failures' => 3, 'rollcall_last_error' => 'old', 'rollcall_422_first' => 2, 'rollcall_422_count' => 2, 'rollcall_batch_size' => 100];
queued($db, [
    row(1, ['event' => 'login.success', 'user_id' => 7, 'meta' => []]),
    (object) ['id' => '2', 'payload' => 'not json'],
    row(3, ['user_id' => 7, 'user_email_hash' => 'kept']),
    row(4, ['user_id' => 99]),
]);
WP::$responses = [WP::respond(202, ['batch_id' => 'B1'])];
$filtered = [];
add_filter('rollcall_http_args', static function ($args, $stream) use (&$filtered) {
    $filtered[] = $stream;

    return $args;
}, 10, 2);
$before = time();
$result = Rollcall_Shipper::ship_events_once();
check('accepted result', ['ok' => true, 'outcome' => 'accepted', 'code' => 202, 'count' => 3, 'batch_id' => 'B1', 'census_wanted' => true, 'stop' => false], $result);
check('the post goes to the events endpoint', 'https://hub.example.org/api/v1/events', WP::$requests[0]['url']);
$args = WP::$requests[0]['args'];
check('request options', ['POST', 15, 0, '1.1', 'uamswp-roll-call/0.1.0-test', true], [$args['method'], $args['timeout'], $args['redirection'], $args['httpversion'], $args['user-agent'], $args['sslverify']]);
check('no local certificate outside .test', false, isset($args['sslcertificates']));
check('headers', [
    'Content-Type' => 'application/json',
    'Accept' => 'application/json',
    'X-RollCall-Install' => 'exampleinstall01',
    'X-RollCall-Signature' => 'sha256='.hash_hmac('sha256', $args['body'], ROLLCALL_INSTALL_KEY),
    'Content-Encoding' => 'gzip',
], $args['headers']);
check('the args filter is told the stream', ['events'], $filtered);
$body = WP::sent(0);
check('envelope', [1, 42, '0.1.0-test'], [$body['schema'], $body['sequence'], $body['agent_version']]);
check('sent_at is the hub format', 1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', $body['sent_at']));
check('a missing email hash is added at ship time', hash_hmac('sha256', 'jdoe@example.org', 'salt-salt-salt-salt'), $body['events'][0]['user_email_hash']);
check('an existing hash is kept', 'kept', $body['events'][1]['user_email_hash']);
check('an unknown user gets none', null, $body['events'][2]['user_email_hash']);
check('empty meta stays an object on the wire', true, strpos(gzdecode($args['body']), '"meta":{}') !== false);
check('every row, readable or not, is deleted', ['DELETE FROM wp_rollcall_queue WHERE id IN (1,2,3,4)'], $db->matching('DELETE'));
check('the sequence advances and the failure state clears', [42, 0, 0, ''], [option('rollcall_seq_events'), option('rollcall_failures'), option('rollcall_backoff_until'), option('rollcall_last_error')]);
check('the 422 counter clears', [0, 0], [option('rollcall_422_first'), option('rollcall_422_count')]);
check('the batch size doubles back', 200, option('rollcall_batch_size'));
check('the ship time is stored', true, option('rollcall_last_ship') >= $before);

$db = fresh();
WP::$options['rollcall_batch_size'] = 300;
queued($db, [row(1)]);
Rollcall_Shipper::ship_events_once();
check('the batch size stops at 500', 500, option('rollcall_batch_size'));

$db = fresh();
queued($db, [row(1)]);
Rollcall_Shipper::ship_events_once();
check('a full batch size stores nothing', null, option('rollcall_batch_size'));

// A duplicate counts as delivered.
$db = fresh();
queued($db, [row(1)]);
WP::$responses = [WP::respond(409, ['reason' => 'duplicate'])];
$result = Rollcall_Shipper::ship_events_once();
check('duplicate', ['duplicate', true, ''], [$result['outcome'], $result['ok'], $result['batch_id']]);
check('duplicate rows are deleted', 1, count($db->matching('DELETE')));
check('duplicate advances the sequence', 1, option('rollcall_seq_events'));

// A stale sequence is corrected and the rows stay.
$db = fresh();
queued($db, [row(1, ['event' => 'logout'])]);
WP::$responses = [WP::respond(409, ['reason' => 'stale_sequence', 'last_sequence' => 90])];
$result = Rollcall_Shipper::ship_events_once();
check('stale', ['stale', true, false, 409], [$result['outcome'], $result['ok'], $result['census_wanted'], $result['code']]);
check('stale takes the hub sequence', 90, option('rollcall_seq_events'));
check('stale keeps the rows', [], array_merge($db->matching('DELETE'), $db->matching('UPDATE')));

// Failures keep the rows and open a backoff window.
$cases = [
    'a transport error' => [new WP_Error('http_request_failed', 'Connection refused'), 0, 'events: http_request_failed Connection refused'],
    'a server error with a reason' => [WP::respond(500, ['reason' => 'boom']), 500, 'events: HTTP 500 boom'],
    'a conflict without a reason' => [WP::respond(409, 'not json'), 409, 'events: HTTP 409'],
    'a stale answer without a number' => [WP::respond(409, ['reason' => 'stale_sequence']), 409, 'events: HTTP 409 stale_sequence'],
    'no status at all' => [['body' => ''], 0, 'events: no response'],
];
foreach ($cases as $label => [$response, $code, $error]) {
    $db = fresh();
    queued($db, [row(8, ['event' => 'logout'])]);
    WP::$responses = [$response];
    $before = time();
    $result = Rollcall_Shipper::ship_events_once();
    check("{$label}: failed", ['failed', false, false, $code], [$result['outcome'], $result['ok'], $result['census_wanted'], $result['code']]);
    check("{$label}: rows stay and count an attempt", [['UPDATE wp_rollcall_queue SET attempts = LEAST(attempts + 1, 65535) WHERE id IN (8)'], []], [$db->matching('UPDATE'), $db->matching('DELETE')]);
    check("{$label}: the error is kept", ' UTC '.$error, substr(option('rollcall_last_error'), 19));
    check("{$label}: one failure, one minute", true, option('rollcall_failures') === 1 && option('rollcall_backoff_until') >= $before + 60 && option('rollcall_backoff_until') <= time() + 60);
    check("{$label}: the sequence does not move", null, option('rollcall_seq_events'));
}

// 413 halves the batch, down to the minimum.
foreach ([[300, 150], [40, 25]] as [$stored, $next]) {
    $db = fresh();
    WP::$options['rollcall_batch_size'] = $stored;
    queued($db, [row(1)]);
    WP::$responses = [WP::respond(413)];
    Rollcall_Shipper::ship_events_once();
    check("413 at {$stored} gives {$next}", $next, option('rollcall_batch_size'));
}

// 422 naming events: only those rows go.
$db = fresh();
WP::$options['rollcall_rejected'] = 4;
queued($db, [row(11), (object) ['id' => '12', 'payload' => 'x'], row(13)]);
WP::$responses = [WP::respond(422, ['fields' => ['events.1.occurred_at']])];
$result = Rollcall_Shipper::ship_events_once();
check('rejected rows', ['rejected_rows', false], [$result['outcome'], $result['ok']]);
check('the named event is the second one sent', ['DELETE FROM wp_rollcall_queue WHERE id IN (13)'], $db->matching('DELETE'));
check('rejected rows are counted, and backoff is lifted', [5, 0, 0], [option('rollcall_rejected'), option('rollcall_backoff_until'), option('rollcall_failures')]);
check('the error says what happened', ' UTC events: the hub rejected 1 malformed rows (HTTP 422); they were removed and the rest will ship', substr(option('rollcall_last_error'), 19));

// A refused row does not end the run: the rows behind it ship in the same one.
$db = fresh();
queued($db, [row(1), row(2)], [row(2)], [row(3, ['event' => 'logout'])]);
WP::$responses = [WP::respond(422, ['fields' => ['events.0.meta']]), WP::respond(422, ['fields' => ['events.0.meta']]), WP::respond(202)];
Rollcall_Shipper::cron_ship();
check('the run goes on past refused rows, to the census after a logout', ['events', 'events', 'events', 'sessions'], array_map(static function ($r) {
    return basename($r['url']);
}, WP::$requests));
check('the refused rows and the shipped one are removed', [
    'DELETE FROM wp_rollcall_queue WHERE id IN (1)',
    'DELETE FROM wp_rollcall_queue WHERE id IN (2)',
    'DELETE FROM wp_rollcall_queue WHERE id IN (3)',
], array_values(array_filter($db->matching('DELETE'), static function ($sql) {
    return strpos($sql, 'WHERE id IN') !== false;
})));

check('the note about them outlives the batches that shipped after', ' UTC events: the hub rejected 1 malformed rows (HTTP 422); they were removed and the rest will ship', substr(option('rollcall_last_error'), 19));

$db = fresh();
queued($db, [row(1)], [row(2)]);
WP::$responses = [WP::respond(422, ['fields' => ['events.0.meta']]), WP::respond(500)];
Rollcall_Shipper::cron_ship();
check('a newer error is not replaced by it', ' UTC events: HTTP 500', substr(option('rollcall_last_error'), 19));

$db = fresh();
$db->answer('SELECT id, event_class, payload', [row(1)]);
WP::$responses = array_fill(0, 30, WP::respond(422, ['fields' => ['events.0.meta']]));
Rollcall_Shipper::cron_ship();
check('refused rows do not lift the limit of twenty batches', 20, count(WP::$requests));

// Control characters never leave the site, whatever queued or built them.
$db = fresh();
queued($db, [row(1, ['user_agent' => "Mozilla/5.0\x01", 'user_login' => "jd\x7Foe", 'meta' => ['username' => "j\x00", 'list' => ["\x1B", 'ok'], "k\x02" => 1, 'n' => 5, 'none' => null]])]);
Rollcall_Shipper::ship_events_once();
$sent = WP::sent(0)['events'][0];
check('control characters in an event are replaced', ["Mozilla/5.0\u{FFFD}", "jd\u{FFFD}oe", ['username' => "j\u{FFFD}", 'list' => ["\u{FFFD}", 'ok'], "k\u{FFFD}" => 1, 'n' => 5, 'none' => null]], [$sent['user_agent'], $sent['user_login'], $sent['meta']]);

$db = fresh();
WP::$options['rollcall_last_error'] = "a\x08b\tc";
Rollcall_Shipper::send_health();
check('and in a health ping, where a tab stays', "a\u{FFFD}b\tc", WP::sent(0)['last_error']);

check('every refused character is replaced', str_repeat("\u{FFFD}", 30), Rollcall_Collector::clean_text(implode('', array_map('chr', array_merge(range(0x00, 0x08), [0x0B, 0x0C], range(0x0E, 0x1F), [0x7F])))));
check('tab, newlines, and other scripts are kept', "a\tb\r\nc \u{00E9}\u{1F600}", Rollcall_Collector::clean_text("a\tb\r\nc \u{00E9}\u{1F600}"));
check('other types are kept', [1, 1.5, true, null], Rollcall_Collector::clean_text([1, 1.5, true, null]));
check('an object stays one, empty or not', '{"a":{},"b":{"1":["x\ufffd"]},"c":[]}', json_encode(Rollcall_Collector::clean_text(['a' => new stdClass, 'b' => (object) ['1' => ["x\x01"]], 'c' => []])));

// 422 naming nothing: set aside on the fifth in a row for the same first row.
$db = fresh();
WP::$responses = [WP::respond(422)];
$outcomes = [];
for ($i = 1; $i <= 5; $i++) {
    queued($db, [row(21), row(22)]);
    $outcomes[] = Rollcall_Shipper::ship_events_once()['outcome'];
    if ($i === 4) {
        check('four rejections are counted', [21, 4], [option('rollcall_422_first'), option('rollcall_422_count')]);
        check('and nothing is deleted yet', [], $db->matching('DELETE'));
    }
}
check('the fifth sets the batch aside', ['failed', 'failed', 'failed', 'failed', 'set_aside'], $outcomes);
check('set aside rows are deleted', ['DELETE FROM wp_rollcall_queue WHERE id IN (21,22)'], $db->matching('DELETE'));
check('the counter starts over', [0, 0], [option('rollcall_422_first'), option('rollcall_422_count')]);
check('the error says what was set aside', ' UTC events: set aside 2 rows after 5 rejections (HTTP 422)', substr(option('rollcall_last_error'), 19));

$db = fresh();
WP::$options += ['rollcall_422_first' => 21, 'rollcall_422_count' => 4];
WP::$responses = [WP::respond(422)];
queued($db, [row(30)]);
Rollcall_Shipper::ship_events_once();
check('a different first row starts the count at one', [30, 1], [option('rollcall_422_first'), option('rollcall_422_count')]);
check('a field list that is not a list names nothing', [], Rollcall_Shipper::rejected_rows('events.0', [1]));
check('an event named twice is one row', [5], Rollcall_Shipper::rejected_rows(['events.0.a', 'events.0.b'], [5]));

// The one-minute job.
$db = fresh();
queued($db, [row(1, ['event' => 'login.success'])]);
Rollcall_Shipper::cron_ship();
check('cron ships the events, then a census after a login', ['events', 'sessions'], array_map(static function ($r) {
    return basename($r['url']);
}, WP::$requests));
check('cron releases the lock', 1, count($db->matching('RELEASE_LOCK')));

$db = fresh();
queued($db, [row(1)], [row(2)]);
Rollcall_Shipper::cron_ship();
check('cron ships until the queue is empty, with no census', 2, count(WP::$requests));

$db = fresh();
$db->answer('SELECT id, event_class, payload', [row(1)]);
Rollcall_Shipper::cron_ship();
check('one run sends at most twenty batches', 20, count(WP::$requests));

$db = fresh();
queued($db, [row(1, ['event' => 'logout'])], [row(2)]);
WP::$responses = [WP::respond(202), WP::respond(500)];
Rollcall_Shipper::cron_ship();
check('a failure ends the run, and backoff holds the census back', ['events', 'events'], array_map(static function ($r) {
    return basename($r['url']);
}, WP::$requests));

$db = fresh();
WP::$options['rollcall_backoff_until'] = time() + 60;
queued($db, [row(1)]);
Rollcall_Shipper::cron_ship();
Rollcall_Shipper::cron_census();
Rollcall_Shipper::cron_roster();
check('in backoff nothing is sent', [], WP::$requests);
check('in backoff the queue is still pruned and the MCP log still read', [true, true], [count($db->matching('DELETE')) > 0, count($db->matching('SHOW TABLES')) > 0]);
Rollcall_Shipper::cron_health();
check('health ignores backoff', 'health', basename(WP::$requests[0]['url']));

// Census.
$db = fresh();
$before = time();
$result = Rollcall_Shipper::send_census();
check('census result', ['ok' => true, 'outcome' => 'accepted', 'code' => 202, 'count' => 0, 'batch_id' => ''], $result);
check('census body', ['agent_version', 'census', 'schema', 'sent_at', 'sequence', 'sessions'], (static function ($keys) {
    sort($keys);

    return $keys;
})(array_keys(WP::sent(0))));
check('census time is stored', true, option('rollcall_last_census') >= $before);

fresh();
WP::$responses = [WP::respond(409, ['reason' => 'stale_sequence', 'last_sequence' => 7]), WP::respond(202, ['batch_id' => 'C2'])];
$result = Rollcall_Shipper::send_census();
check('a stale census is sent once more with the next number', [true, 'C2', 2, 8], [$result['ok'], $result['batch_id'], count(WP::$requests), WP::sent(1)['sequence']]);
check('the sessions sequence is its own', 8, option('rollcall_seq_sessions'));

fresh();
WP::$responses = [WP::respond(500)];
$result = Rollcall_Shipper::send_census();
check('a failed census', [false, 'failed', 500, null], [$result['ok'], $result['outcome'], $result['code'], option('rollcall_last_census')]);

fresh();
Rollcall_Shipper::cron_census();
check('the census job sends one census', ['sessions'], array_map(static function ($r) {
    return basename($r['url']);
}, WP::$requests));

// A body that cannot be encoded is not sent.
fresh();
WP::$json_fails = true;
$result = Rollcall_Shipper::send_census();
check('an unencodable census is not sent', [[], false, 'failed', 0], [WP::$requests, $result['ok'], $result['outcome'], $result['code']]);
check('and says why', ' UTC json encode failed', substr(option('rollcall_last_error'), 19));

// Health.
$db = fresh();
$db->answer('SELECT COUNT', '3');
$db->answer('SELECT MIN', '2026-09-28 17:00:00');
WP::$options += ['rollcall_last_ship' => 1790614800, 'rollcall_last_error' => str_repeat('e', 600), 'rollcall_disabled_classes' => ['content'], 'rollcall_blocklist' => ['version' => 'v1', 'entries' => []]];
$result = Rollcall_Shipper::send_health();
$body = WP::sent(0);
check('health result', ['ok' => true, 'outcome' => 'accepted', 'code' => 202, 'batch_id' => '', 'error' => ''], $result);
check('health fields', [
    'wp_version' => '6.8',
    'php_version' => PHP_VERSION,
    'multisite' => false,
    'queue_depth' => 3,
    'oldest_queued_at' => '2026-09-28T17:00:00.000000Z',
    'last_ship_at' => '2026-09-28T17:00:00.000000Z',
    'last_error' => str_repeat('e', 500),
    'blocklist_version' => 'v1',
    'disabled_classes' => ['content'],
    'sites' => [['blog_id' => 1, 'name' => 'Example &amp; Clinic', 'url' => 'https://clinic.example.org/']],
], array_diff_key($body, array_flip(['schema', 'sequence', 'sent_at', 'agent_version'])));

fresh();
WP::$multisite = true;
WP::$sites = [(object) ['blog_id' => '4', 'blogname' => str_repeat('s', 300), 'domain' => 'sites.example.org', 'path' => '/four/']];
Rollcall_Shipper::send_health();
$body = WP::sent(0);
check('empty health values are null', [null, null, null, null, true], [$body['oldest_queued_at'], $body['last_ship_at'], $body['last_error'], $body['blocklist_version'], $body['multisite']]);
check('multisite sites are listed over https', [['blog_id' => 4, 'name' => str_repeat('s', 255), 'url' => 'https://sites.example.org/four/']], $body['sites']);
check('up to 2000 sites that are not deleted', [['number' => 2000, 'deleted' => 0]], WP::$fired['get_sites'][0]);

foreach (['sixteen-chars-ok' => 'sixteen-chars-ok', str_repeat('x', 128) => str_repeat('x', 128), 'too-short-salt!' => null, str_repeat('x', 129) => null] as $offered => $kept) {
    fresh();
    WP::$responses = [WP::respond(202, ['config' => ['email_salt' => $offered]])];
    Rollcall_Shipper::send_health();
    check('a salt of '.strlen($offered).' characters is '.($kept === null ? 'refused' : 'stored'), $kept, option('rollcall_email_salt'));
}
fresh();
WP::$responses = [WP::respond(202, ['config' => ['email_salt' => 12345678901234567, 'blocklist' => ['version' => 'v9', 'entries' => []]]])];
$before = time();
Rollcall_Shipper::send_health();
check('a salt that is not text is refused', null, option('rollcall_email_salt'));
check('the block list is stored', 'v9', Rollcall_Blocklist::version());
check('the health time is stored', true, option('rollcall_last_health') >= $before);

fresh();
WP::$responses = [WP::respond(409, ['reason' => 'stale_sequence', 'last_sequence' => 3]), WP::respond(202)];
check('a stale health ping is sent once more', [true, 2, 4], [Rollcall_Shipper::send_health()['ok'], count(WP::$requests), WP::sent(1)['sequence']]);

fresh();
WP::$responses = [new WP_Error('http_request_failed', 'timed out')];
$result = Rollcall_Shipper::send_health();
check('a failed health ping reports the transport error', [false, 'health: http_request_failed timed out'], [$result['ok'], $result['error']]);
check('and stores nothing', null, option('rollcall_last_health'));

// Roster.
$db = fresh();
$db->answer('SELECT ID FROM wp_users', range(1, 1001));
$db->answer('SELECT ID, user_login', static function ($sql) {
    preg_match('/IN \(([\d,]+)\)/', $sql, $m);

    return array_map(static function ($id) {
        return (object) ['ID' => $id, 'user_login' => "user{$id}", 'user_email' => "user{$id}@example.org", 'user_registered' => '2026-01-02 03:04:05', 'display_name' => "User {$id}"];
    }, explode(',', $m[1]));
});
$pages = [];
$before = time();
$summary = Rollcall_Shipper::send_roster(static function ($page) use (&$pages) {
    $pages[] = [$page['page'], $page['pages'], $page['count'], $page['outcome'], $page['code']];
});
check('two pages are sent', [[1, 2, 1000, 'accepted', 202], [2, 2, 1, 'accepted', 202]], $pages);
check('summary', [true, 2, 2, 1001], [$summary['ok'], $summary['pages'], $summary['sent'], $summary['accounts']]);
$first = WP::sent(0)['roster'];
$second = WP::sent(1)['roster'];
check('pages share one roster id and time', [$summary['roster_id'], $first['taken_at'], 1, 2], [$second['id'], $second['taken_at'], $first['page'], $second['page']]);
check('the roster has its own sequence', 2, option('rollcall_seq_accounts'));
check('the roster time and size are stored', [true, 1001], [option('rollcall_last_roster') >= $before, option('rollcall_last_roster_count')]);

$db = fresh();
$db->answer('SELECT ID FROM wp_users', range(1, 2001));
WP::$responses = [WP::respond(202), WP::respond(500)];
$summary = Rollcall_Shipper::send_roster();
check('the first refused page stops the roster', [false, 3, 1, 2], [$summary['ok'], $summary['pages'], $summary['sent'], count($summary['results'])]);
check('an unfinished roster stores no time', null, option('rollcall_last_roster'));

fresh();
WP::$responses = [WP::respond(409, ['reason' => 'stale_sequence', 'last_sequence' => 5]), WP::respond(409, ['reason' => 'duplicate'])];
$summary = Rollcall_Shipper::send_roster();
check('a stale page is sent once more, and a duplicate counts', [true, 1, 'duplicate', 2], [$summary['ok'], $summary['sent'], $summary['results'][0]['outcome'], count(WP::$requests)]);

fresh();
Rollcall_Shipper::cron_roster();
check('the daily job sends the roster', ['accounts'], array_map(static function ($r) {
    return basename($r['url']);
}, WP::$requests));

// Outside .test the local certificate authority is not used, even when its file is there.
[$home, $ca] = fake_herd_home();
file_put_contents($ca, 'not a real certificate');
putenv('HOME='.$home);
fresh();
Rollcall_Shipper::send_health();
check('a public hub never gets the local authority', false, isset(WP::$requests[0]['args']['sslcertificates']));
putenv('HOME');

// Every cron job gives the lock back.
foreach (['cron_ship', 'cron_census', 'cron_health', 'cron_roster'] as $job) {
    $db = fresh();
    Rollcall_Shipper::{$job}();
    check("{$job} releases the lock it took", [1, 1], [count($db->matching('GET_LOCK')), count($db->matching('RELEASE_LOCK'))]);
}

// Backoff adds up to a fifth again, so that installs do not retry together.
$db = fresh();
WP::$rand_high = true;
queued($db, [row(1, ['event' => 'logout'])]);
WP::$responses = [WP::respond(500)];
$before = time();
Rollcall_Shipper::ship_events_once();
check('the jitter is added to the delay', true, option('rollcall_backoff_until') >= $before + 72 && option('rollcall_backoff_until') <= time() + 72);

finish();
