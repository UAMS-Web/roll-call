<?php

/**
 * The WP-CLI commands: what each says, and when it stops with an error.
 */
require __DIR__.'/../wp.php';
require __DIR__.'/../wp-cli.php';
foreach (['class-settings', 'class-queue', 'class-collector', 'class-census', 'class-roster', 'class-blocklist', 'class-shipper', 'integrations/uamswp-mcp', 'class-cli'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}

function wp_roles()
{
    return (object) ['roles' => []];
}

/** Runs one command on a fresh install and returns what it said. */
function command($name, array $responses = [], ?Closure $setup = null, array $assoc = [])
{
    WP::reset();
    Rollcall_Settings::reset_classes_cache();
    WP_CLI::$said = [];
    WP::$responses = $responses;
    if ($setup) {
        $setup($GLOBALS['wpdb']);
    }
    try {
        (new Rollcall_CLI)->{$name}([], $assoc);
    } catch (WP_CLI_Stop $e) {
        // The command ended at its error.
    }

    return WP_CLI::$said;
}

function queued($db, array ...$batches)
{
    $db->answer('SELECT id, event_class, payload', static function () use (&$batches) {
        return $batches ? array_shift($batches) : [];
    });
}

function row($id, $event = 'post.updated')
{
    return (object) ['id' => (string) $id, 'event_class' => 'content', 'attempts' => '0', 'payload' => json_encode(['event' => $event])];
}

// Without the constants.
foreach (['ship', 'census', 'backfill', 'test_hub'] as $name) {
    check("{$name} stops when unconfigured", [['error', 'ROLLCALL_HUB_URL is not defined in wp-config.php.']], command($name));
    check("{$name} sends nothing then", [], WP::$requests);
}

define('ROLLCALL_HUB_URL', 'https://hub.example.org');
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

// status.
check('status prints a table by default', [['table', 'table field,value 20 Configured']], command('status'));
check('status takes a format', 'json field,value 20 Configured', command('status', [], null, ['format' => 'json'])[0][1]);

// A held lock.
$locked = static function ($db) {
    $db->answer('GET_LOCK', '0');
};
foreach (['ship', 'census', 'backfill'] as $name) {
    check("{$name} stops when another run holds the lock", [['error', 'Another Roll Call run holds the lock. Try again in a minute.']], command($name, [], $locked));
    check("{$name} does not release a lock it did not take", [], $GLOBALS['wpdb']->matching('RELEASE_LOCK'));
}

// ship.
check('an empty queue', [['success', 'Shipped 0 events in 0 batches. Queue depth now 0.']], command('ship'));
check('and releases the lock', 1, count($GLOBALS['wpdb']->matching('RELEASE_LOCK')));

$said = command('ship', [WP::respond(409, ['reason' => 'stale_sequence', 'last_sequence' => 4]), WP::respond(202, ['batch_id' => 'B1']), WP::respond(409, ['reason' => 'duplicate']), WP::respond(202, ['batch_id' => 'C1'])], static function ($db) {
    $db->answer('created_at <', 3);
    queued($db, [row(1)], [row(1, 'login.success')], [(object) ['id' => '2', 'payload' => 'x']], [row(3)]);
});
check('stale, accepted, unreadable and duplicate batches, then a census', [
    ['warning', 'Cap rules dropped 3 activity rows.'],
    ['log', 'Hub reported a stale sequence; corrected, resending.'],
    ['log', 'Batch B1: 1 events, accepted (HTTP 202).'],
    ['warning', 'Discarded 1 unreadable rows.'],
    ['log', 'Batch -: 1 events, duplicate (HTTP 409).'],
    ['log', 'Census: 0 sessions, accepted (HTTP 202), batch C1.'],
    ['success', 'Shipped 2 events in 2 batches. Queue depth now 0.'],
], $said);

$said = command('ship', [WP::respond(202, ['batch_id' => 'B1']), WP::respond(500)], static function ($db) {
    queued($db, [row(1, 'logout')], [row(2), row(3)], [row(4)]);
    $db->answer('SELECT COUNT', '3');
});
check('a failure stops the run, with no census', ['log', 'warning', 'error'], array_column($said, 0));
check('the warning says why', 1, preg_match('/^Batch of 2 events failed: failed \(HTTP 500\)\. .+ UTC events: HTTP 500$/', $said[1][1]));
check('the error says how far it got', 'Shipped 1 events in 1 batches before a failure. Queue depth now 3.', $said[2][1]);
check('the lock is released first', 1, count($GLOBALS['wpdb']->matching('RELEASE_LOCK')));
check('two requests', 2, count(WP::$requests));

$said = command('ship', [WP::respond(422, ['fields' => ['events.0.meta']]), WP::respond(202, ['batch_id' => 'B2'])], static function ($db) {
    queued($db, [row(1), row(2)], [row(2)]);
});
check('refused rows are reported, and the rest ship', ['warning', 'log', 'error'], array_column($said, 0));
check('the warning says how many', 1, preg_match('/ UTC events: the hub rejected 1 malformed rows \(HTTP 422\)/', $said[0][1]));
check('only what shipped is counted', 'Shipped 1 events in 1 batches, but the hub refused some rows. Queue depth now 0.', $said[2][1]);
check('and the site keeps the note', $said[0][1], WP::$options['rollcall_last_error']);

$said = command('ship', [], static function ($db) {
    $db->answer('SHOW TABLES', 'wp_uamswp_mcp_audit');
    $db->answer('SELECT MAX(id)', '1');
    $db->answer('FROM wp_uamswp_mcp_audit WHERE', [(object) ['id' => '1', 'created_at' => '2026-09-28 17:00:00', 'user_id' => '0', 'ability' => 'example/read', 'post_id' => '0', 'outcome' => 'ok', 'input_hash' => '', 'fields' => '', 'duration_ms' => '1', 'request_id' => 'r']]);
});
check('forwarded audit rows are reported', ['log', 'Queued 1 UAMSWP MCP audit rows.'], $said[0]);

$said = command('ship', [], static function ($db) {
    $db->answer('SELECT id, event_class, payload', [row(1)]);
});
check('a queue that never empties stops after 1000 batches', [1001, 'Shipped 1000 events in 1000 batches. Queue depth now 0.'], [count($said), end($said)[1]]);

// census.
check('census sent', [['success', 'Census sent: 0 sessions, batch C9 (HTTP 202).']], command('census', [WP::respond(202, ['batch_id' => 'C9'])]));
$said = command('census', [WP::respond(500)]);
check('census failed', 1, preg_match('/^Census of 0 sessions failed: failed \(HTTP 500\)\. .+ UTC sessions: HTTP 500$/', $said[0][1]));
check('as an error', ['error'], array_column($said, 0));

// backfill.
$said = command('backfill', [WP::respond(202, ['batch_id' => 'R1']), WP::respond(202)]);
check('backfill', ['log', 'log', 'success'], array_column($said, 0));
check('the page line', 'Roster page 1/1: 0 accounts, accepted (HTTP 202), batch R1.', $said[0][1]);
check('the census line', 'Census: 0 sessions, accepted (HTTP 202), batch -.', $said[1][1]);
check('the summary', 1, preg_match('/^Backfill sent: roster [0-9a-f-]{36} with 0 accounts in 1 pages, and 0 sessions\.$/', $said[2][1]));
$said = command('backfill', [WP::respond(500)]);
check('a refused roster stops before the census', [['log', 'error'], 1], [array_column($said, 0), count(WP::$requests)]);
check('and says how far it got', 0, strpos($said[1][1], 'Roster stopped after 0 of 1 pages. '));
check('and releases the lock', 1, count($GLOBALS['wpdb']->matching('RELEASE_LOCK')));
$said = command('backfill', [WP::respond(202), WP::respond(500)]);
check('a failed census after the roster', ['log', 'log', 'error'], array_column($said, 0));
check('says so', 0, strpos($said[2][1], 'Roster sent, but the census failed. '));

// test-hub.
$hub = ['log', 'Hub: https://hub.example.org  Install ID: exampleinstall01'];
check('accepted', [$hub, ['log', 'HTTP status: 202'], ['log', 'Signature accepted.'], ['log', 'Email salt known: yes'], ['success', 'Health ping accepted, batch H1.']], command('test_hub', [WP::respond(202, ['batch_id' => 'H1', 'config' => ['email_salt' => 'salt-salt-salt-salt']])]));
check('no salt yet', ['log', 'Email salt known: no'], command('test_hub', [WP::respond(202)])[3]);
check('no response', [$hub, ['error', 'No response from the hub: health: http_request_failed timed out']], command('test_hub', [new WP_Error('http_request_failed', 'timed out')]));
check('signature rejected', [$hub, ['log', 'HTTP status: 401'], ['error', 'Signature rejected (401). Check ROLLCALL_INSTALL_KEY against the hub.']], command('test_hub', [WP::respond(401)]));
check('refused otherwise', [$hub, ['log', 'HTTP status: 500'], ['error', 'Hub did not accept the ping: failed.']], command('test_hub', [WP::respond(500)]));

finish();
