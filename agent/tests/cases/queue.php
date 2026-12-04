<?php

/**
 * The local queue table: what each method writes and reads, and the cap rules.
 */
require __DIR__.'/../wp.php';
require __DIR__.'/../../includes/class-queue.php';

$db = $GLOBALS['wpdb'];
check('table name uses the base prefix', 'wp_rollcall_queue', Rollcall_Queue::table());

Rollcall_Queue::install();
$sql = WP::$fired['dbDelta'][0][0];
check('install creates the table', 0, strpos($sql, 'CREATE TABLE wp_rollcall_queue ('));
check('install uses the charset', true, strpos($sql, 'DEFAULT CHARACTER SET utf8mb4') !== false);
check('install stores the schema version', ROLLCALL_DB_VERSION, WP::$options['rollcall_db_version']);

$event = ['event' => 'login.success', 'blog_id' => '3', 'occurred_at' => '2026-09-28T17:00:00.123456Z', 'url' => 'https://clinic.example.org/é'];
check('insert succeeds', true, Rollcall_Queue::insert($event, 'authentication'));
[$table, $data, $format] = $db->inserts[0];
check('insert goes to the queue', 'wp_rollcall_queue', $table);
check('insert writes these columns', [
    'blog_id' => 3,
    'event_class' => 'authentication',
    'payload' => '{"event":"login.success","blog_id":"3","occurred_at":"2026-09-28T17:00:00.123456Z","url":"https://clinic.example.org/é"}',
    'created_at' => '2026-09-28 17:00:00.123456',
    'attempts' => 0,
], $data);
check('insert states the column formats', ['%d', '%s', '%s', '%s', '%d'], $format);
$db->insert_result = false;
check('a failed write is reported', false, Rollcall_Queue::insert($event, 'authentication'));
$db->insert_result = 1;
// NAN has no JSON form, and core cannot repair it.
check('an event that cannot be encoded is not written', false, Rollcall_Queue::insert(['blog_id' => 1, 'occurred_at' => '', 'bad' => NAN], 'content'));
check('nothing was written for it', 2, count($db->inserts));

$db->answer('SELECT id, event_class, payload, attempts', [(object) ['id' => '1']]);
check('fetch returns the rows', 1, count(Rollcall_Queue::fetch('7')));
check('fetch takes the oldest first up to the limit', 'SELECT id, event_class, payload, attempts FROM wp_rollcall_queue ORDER BY id ASC LIMIT 7', end($db->log));
$db->answer('SELECT id, event_class, payload, attempts', null);
check('fetch answers an array when the query fails', [], Rollcall_Queue::fetch(7));

$db->log = [];
Rollcall_Queue::delete([]);
Rollcall_Queue::delete([0, 'x']);
check('delete of nothing runs no statement', [], $db->log);
Rollcall_Queue::delete(['5', 0, 6]);
check('delete names the ids', ['DELETE FROM wp_rollcall_queue WHERE id IN (5,6)'], $db->log);
$db->log = [];
Rollcall_Queue::delete(range(1, 501));
check('delete works in chunks of 500', 2, count($db->log));
check('the second chunk holds the rest', 'DELETE FROM wp_rollcall_queue WHERE id IN (501)', $db->log[1]);

$db->log = [];
Rollcall_Queue::touch_attempts([0]);
check('touch of nothing runs no statement', [], $db->log);
Rollcall_Queue::touch_attempts(['4', 9]);
check('touch counts an attempt, capped at the column size', ['UPDATE wp_rollcall_queue SET attempts = LEAST(attempts + 1, 65535) WHERE id IN (4,9)'], $db->log);

$db->answer('SELECT COUNT', '12');
check('depth is the row count', 12, Rollcall_Queue::depth());
check('depth counts with errors suppressed, and shows them again', [1, false], [count($db->quiet), $db->suppressed]);
$db->answer('SELECT COUNT', null);
check('depth of a missing table is zero', 0, Rollcall_Queue::depth());
$db->answer('SELECT MIN', '2026-09-28 17:00:00.000000');
check('oldest is the earliest created time', '2026-09-28 17:00:00.000000', Rollcall_Queue::oldest());
$db->answer('SELECT MIN', null);
check('oldest of an empty queue is null', null, Rollcall_Queue::oldest());
check('oldest reads with errors suppressed, and shows them again', [2, false], [count($db->matching('SELECT MIN')) === count(array_filter($db->quiet, static function ($sql) {
    return strpos($sql, 'SELECT MIN') !== false;
})) ? 2 : 0, $db->suppressed]);

// Prune: only the age rule has anything to do.
WP::reset();
$db = $GLOBALS['wpdb'];
$db->answer('SELECT COUNT', '10');
$db->answer('created_at <', 3);
$db->answer('SELECT id, created_at', []);
$before = time();
check('prune counts the aged rows', 3, Rollcall_Queue::prune());
$aged = $db->matching('created_at <')[0];
check('aged activity rows go, authentication and identity stay', 0, strpos($aged, "DELETE FROM wp_rollcall_queue WHERE event_class NOT IN ('authentication','identity') AND created_at < '"));
preg_match("/created_at < '([^']+)'/", $aged, $m);
$cutoff = strtotime($m[1].' UTC');
check('the cutoff is seven days back', true, $cutoff >= $before - 604800 && $cutoff <= time() - 604800);
check('dropped rows are counted in the option', 3, WP::$options['rollcall_dropped']);
check('under both caps, nothing else is deleted', 1, count($db->matching('DELETE')));
Rollcall_Queue::prune();
check('another prune adds to the earlier count', 6, WP::$options['rollcall_dropped']);

// Prune: nothing to drop leaves the option alone.
WP::reset();
$db = $GLOBALS['wpdb'];
$db->answer('SELECT COUNT', '20000');
check('prune of a queue at the cap drops nothing', 0, Rollcall_Queue::prune());
check('no count is stored when nothing was dropped', false, isset(WP::$options['rollcall_dropped']));
check('at the cap, only the age rule runs', 1, count($db->matching('DELETE')));

// Prune: over both caps, and forged cron hits.
WP::reset();
$db = $GLOBALS['wpdb'];
$db->answer('SELECT COUNT', '100007');
$db->answer('created_at <', 0);
$db->answer('ORDER BY id ASC LIMIT 80007', 2);
$db->answer('ORDER BY id ASC LIMIT 7', 7);
$db->answer('SELECT id, created_at', [
    (object) ['id' => '1', 'created_at' => '2026-09-28 17:00:00'],
    (object) ['id' => '2', 'created_at' => '2026-09-28 17:09:59'],
    (object) ['id' => '3', 'created_at' => '2026-09-28 17:10:00'],
    (object) ['id' => '4', 'created_at' => '2026-09-28 17:10:01'],
]);
check('prune counts the excess, the repeated cron hits, and the hard excess', 11, Rollcall_Queue::prune());
check('over 20,000, only activity rows go', ["DELETE FROM wp_rollcall_queue WHERE event_class NOT IN ('authentication','identity') ORDER BY id ASC LIMIT 80007"], $db->matching('LIMIT 80007'));
check('over 100,000, any row goes', ['DELETE FROM wp_rollcall_queue ORDER BY id ASC LIMIT 7'], $db->matching('FROM wp_rollcall_queue ORDER BY id ASC LIMIT 7'));
check('one cron hit per ten minutes is kept', ['DELETE FROM wp_rollcall_queue WHERE id IN (2,4)'], $db->matching('id IN ('));
// The pattern as the stand-in's prepare() quotes it: the whole event name, nothing wider.
check('cron hits are found by class and by their whole event name', ["SELECT id, created_at FROM wp_rollcall_queue WHERE event_class = 'platform' AND payload LIKE '".addslashes('%'.$db->esc_like('"event":"cron.spawned_manually"').'%')."' ORDER BY id ASC LIMIT 5000"], $db->matching('SELECT id, created_at'));

finish();
