<?php

use App\Jobs\ApplyRetention;
use App\Jobs\ComputeSignals;
use App\Jobs\DiffSessionCensus;
use App\Jobs\IngestBatch;
use App\Jobs\SendDigest;
use App\Jobs\SyncAccountRoster;
use App\Mail\AlertMail;
use App\Mail\DigestMail;
use App\Models\Account;
use App\Models\ActivitySample;
use App\Models\AlertNotification;
use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Heartbeat;
use App\Models\Identity;
use App\Models\Install;
use App\Models\Session;
use App\Models\Signal;
use App\Services\AccountResolver;
use App\Services\IpClassifier;
use App\Services\SignalEngine;
use App\Services\UserAgentParser;
use App\Support\EventDigest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\FakeGeoIp;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-30 17:00:00', 'UTC'));
});

function stamp(Carbon $at): string
{
    return $at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z');
}

function jobInstall(array $attributes = []): Install
{
    return makeInstall($attributes)[0];
}

/** A batch as the API leaves it for the queue: stored, not yet processed. */
function queuedBatch(Install $install, string $stream, ?array $payload, array $extra = []): Batch
{
    static $sequence = 0;
    $sequence++;

    return Batch::forceCreate($extra + [
        'install_id' => $install->id, 'stream' => $stream, 'sequence' => $sequence, 'body_hash' => hash('sha256', 'body'.$sequence.$install->public_id),
        'signature' => str_repeat('c', 64), 'item_count' => 0, 'received_at' => now(), 'status' => 'pending', 'payload' => $payload,
    ]);
}

function runJob(object $job): mixed
{
    return app()->call([$job, 'handle']);
}

function sendEvents(Install $install, array $events): Batch
{
    $batch = queuedBatch($install, 'events', envelope(1, ['events' => $events]));
    runJob(new IngestBatch($batch->id));

    return $batch->refresh();
}

function sendCensus(Install $install, array $sessions, ?Carbon $takenAt = null, mixed $complete = true): Batch
{
    $batch = queuedBatch($install, 'sessions', envelope(1, [
        'census' => ['taken_at' => stamp($takenAt ?? now()), 'complete' => $complete],
        'sessions' => $sessions,
    ]));
    runJob(new DiffSessionCensus($batch->id));

    return $batch->refresh();
}

function sendRoster(Install $install, array $accounts, ?string $id = null, ?Carbon $takenAt = null, int $page = 1, int $pages = 1): Batch
{
    $id ??= (string) Str::uuid();
    $batch = queuedBatch($install, 'accounts', envelope(1, [
        'roster' => ['id' => $id, 'taken_at' => stamp($takenAt ?? now()), 'page' => $page, 'pages' => $pages],
        'accounts' => $accounts,
    ]), ['roster_id' => strtolower($id), 'roster_page' => $page, 'roster_pages' => $pages]);
    runJob(new SyncAccountRoster($batch->id));

    return $batch->refresh();
}

/** A roster row with only what a row must have. */
function bareRow(array $extra = []): array
{
    return $extra + ['user_id' => 12];
}

function rosterAccount(int $user = 12): Account
{
    return Account::query()->where('wp_user_id', $user)->sole();
}

/** Every statement run while the callback runs. */
function statements(Closure $during): array
{
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $during();

    return $sql;
}

// ---- What every ingest job shares ----

dataset('ingest jobs', [
    'events' => [IngestBatch::class, 'events'],
    'census' => [DiffSessionCensus::class, 'sessions'],
    'roster' => [SyncAccountRoster::class, 'accounts'],
]);

it('retries five times, waiting longer each time', function (string $job): void {
    expect([(new $job('x'))->tries, (new $job('x'))->backoff])->toBe([5, [10, 60, 300]]);
})->with('ingest jobs');

it('does nothing for a batch that is gone, done, or empty', function (string $job, string $stream): void {
    $install = jobInstall();
    $done = queuedBatch($install, $stream, envelope(1), ['status' => 'processed']);
    $empty = queuedBatch($install, $stream, null);

    foreach ([(string) Str::ulid(), $done->id, $empty->id] as $id) {
        runJob(new $job($id));
    }

    expect($done->fresh()->only(['status', 'processed_at']))->toBe(['status' => 'processed', 'processed_at' => null])
        ->and($done->fresh()->payload)->not->toBeNull()
        ->and($empty->fresh()->status)->toBe('pending');
})->with('ingest jobs');

it('records a failure by its class, and by its SQL state for the database, never its message', function (string $job, string $stream): void {
    $batch = queuedBatch(jobInstall(), $stream, envelope(1));
    $other = queuedBatch(jobInstall(['url' => 'https://library.example.org']), $stream, envelope(1));

    new $job($batch->id)->failed(new RuntimeException('rae@example.org'));

    expect($batch->fresh()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'RuntimeException'])
        ->and($batch->fresh()->payload)->not->toBeNull()
        ->and($other->fresh()->status)->toBe('pending');

    $previous = new PDOException('rae@example.org');
    new ReflectionProperty(Exception::class, 'code')->setValue($previous, '23505');
    new $job($batch->id)->failed(new QueryException('pgsql', 'select 1', [], $previous));

    expect($batch->fresh()->error)->toBe(QueryException::class.' (SQLSTATE 23505)');
})->with('ingest jobs');

it('forgets the error of a batch it processes at last', function (string $job, string $stream, array $body): void {
    $batch = queuedBatch(jobInstall(), $stream, envelope(1, $body), ['status' => 'failed', 'error' => 'RuntimeException']);

    runJob(new $job($batch->id));

    expect($batch->fresh()->only(['status', 'error']))->toBe(['status' => 'processed', 'error' => null]);
})->with([
    'events' => fn (): array => [IngestBatch::class, 'events', ['events' => []]],
    'census' => fn (): array => [DiffSessionCensus::class, 'sessions', ['census' => ['taken_at' => stamp(now()), 'complete' => true], 'sessions' => []]],
    'roster' => fn (): array => [SyncAccountRoster::class, 'accounts', ['roster' => ['id' => (string) Str::uuid(), 'taken_at' => stamp(now()), 'page' => 1, 'pages' => 1], 'accounts' => []]],
]);

it('leaves alone what another run has finished', function (string $job, string $stream): void {
    $batch = queuedBatch(jobInstall(), $stream, null, ['status' => 'processed']);

    new $job($batch->id)->failed(new RuntimeException('x'));

    expect($batch->fresh()->only(['status', 'error']))->toBe(['status' => 'processed', 'error' => null]);
})->with('ingest jobs');

it('applies nothing when another run finishes the batch while this one waits its turn', function (string $job, string $stream, array $body, string $stores): void {
    $batch = queuedBatch(jobInstall(), $stream, envelope(1, $body));
    $done = false;
    DB::listen(function ($query) use (&$done, $batch): void {
        if (! $done && str_ends_with($query->sql, 'for no key update')) {
            $done = true;
            DB::table('batches')->where('id', $batch->id)->update(['status' => 'processed', 'payload' => null]);
        }
    });

    runJob(new $job($batch->id));

    expect($done)->toBeTrue()->and($stores::query()->count())->toBe(0);
})->with([
    'events' => fn (): array => [IngestBatch::class, 'events', ['events' => [sampleEvent()]], Event::class],
    'census' => fn (): array => [DiffSessionCensus::class, 'sessions', ['census' => ['taken_at' => stamp(now()), 'complete' => true], 'sessions' => [sampleSession()]], Session::class],
    'roster' => fn (): array => [SyncAccountRoster::class, 'accounts', ['roster' => ['id' => (string) Str::uuid(), 'taken_at' => stamp(now()), 'page' => 1, 'pages' => 1], 'accounts' => [bareRow()]], Account::class],
]);

// ---- Events ----

it('stores each field of an event as sent', function (): void {
    $install = jobInstall();
    $uuid = (string) Str::uuid();
    sendEvents($install, [sampleEvent([
        'event_id' => strtoupper($uuid), 'actor_id' => 3, 'object_type' => 'post', 'object_id' => 7, 'object_label' => 'b'.str_repeat('a', 299),
        'user_agent' => 'b'.str_repeat('a', 599), 'roles' => ['x' => 'editor'],
    ])]);
    $event = Event::query()->sole();

    expect($event->only(['event_uuid', 'user_email_hash', 'ua_family', 'ua_os', 'request_id', 'actor_id']))->toBe([
        'event_uuid' => $uuid,
        'user_email_hash' => hash_hmac('sha256', 'rmarlowe@example.org', 'test-email-salt-0123456789abcdef0123'),
        'ua_family' => (new UserAgentParser)->parse('b')['family'], 'ua_os' => (new UserAgentParser)->parse('b')['os'],
        'request_id' => 'a1b2c3d4e5f60718', 'actor_id' => 3,
    ])
        ->and($event->user_agent)->toBe('b'.str_repeat('a', 511))
        ->and($event->object_label)->toBe('b'.str_repeat('a', 251).'...')
        ->and($event->roles)->toBe(['editor'])
        ->and($event->row_hash)->toBe(EventDigest::rowHash((array) DB::table('events')->where('id', $event->id)->first()));
});

it('stores the browser and system it reads from the user agent', function (): void {
    sendEvents(jobInstall(), [sampleEvent()]);

    expect(Event::query()->sole()->only(['ua_family', 'ua_os']))->toBe(['ua_family' => 'Safari', 'ua_os' => 'macOS']);
});

it('reads an event that leaves out what it may', function (): void {
    $event = sampleEvent();
    unset($event['user_email_hash'], $event['roles'], $event['request_id'], $event['actor_id'], $event['ip'], $event['meta']);
    sendEvents(jobInstall(), [$event]);

    expect(Event::query()->sole()->only(['user_email_hash', 'roles', 'request_id', 'actor_id', 'ip']))
        ->toBe(['user_email_hash' => null, 'roles' => [], 'request_id' => null, 'actor_id' => null, 'ip' => null]);
});

it('marks the batch processed and drops what was sent', function (): void {
    $batch = sendEvents(jobInstall(), [sampleEvent()]);

    expect([$batch->status, $batch->payload, $batch->event_count, $batch->processed_at->timestamp])->toBe(['processed', null, 1, now()->timestamp]);
});

it('applies events oldest first, whatever order they were sent in', function (): void {
    sendEvents(jobInstall(), [
        sampleEvent(['roles' => ['administrator'], 'occurred_at' => stamp(now())]),
        sampleEvent(['roles' => ['author'], 'occurred_at' => stamp(now()->subHour())]),
    ]);

    expect(rosterAccount()->rolesFor(1))->toBe(['administrator']);
});

it('stores the events of a batch oldest first', function (): void {
    sendEvents(jobInstall(), [
        sampleEvent(['occurred_at' => stamp(now())]),
        sampleEvent(['occurred_at' => stamp(now()->subHour())]),
    ]);

    expect(Event::query()->orderBy('id')->pluck('batch_position')->all())->toBe([1, 0]);
});

it('looks up each site and address once in a batch', function (): void {
    $install = jobInstall();
    $ips = new class(new FakeGeoIp) extends IpClassifier
    {
        public int $described = 0;

        public function describe(?string $ip): array
        {
            $this->described++;

            return parent::describe($ip);
        }
    };
    $batch = queuedBatch($install, 'events', envelope(1, ['events' => [sampleEvent(), sampleEvent()]]));
    $sql = statements(fn () => new IngestBatch($batch->id)->handle($ips, new UserAgentParser, app(AccountResolver::class)));

    expect($ips->described)->toBe(1)
        ->and(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'select * from "sites"'))))->toHaveCount(1);
});

it('inserts events 250 at a time', function (int $events, int $inserts): void {
    $batch = queuedBatch(jobInstall(), 'events', envelope(1, ['events' => array_map(fn (): array => sampleEvent(), range(1, $events))]));
    $sql = statements(fn (): mixed => runJob(new IngestBatch($batch->id)));

    expect(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'insert into "events"'))))->toHaveCount($inserts)
        ->and(Event::query()->count())->toBe($events);
})->with([[250, 1], [251, 2]]);

it('moves the last login forward, for a login only', function (): void {
    $install = jobInstall();
    sendEvents($install, [sampleEvent(['event' => 'post.updated'])]);

    expect(rosterAccount()->last_login_at)->toBeNull();

    sendEvents($install, [sampleEvent(['occurred_at' => stamp(now()->subHour())])]);
    sendEvents($install, [sampleEvent(['occurred_at' => stamp(now()->subHours(2))])]);
    sendEvents($install, [sampleEvent(['event' => 'post.updated'])]);

    expect(rosterAccount()->last_login_at->timestamp)->toBe(now()->subHour()->timestamp);
});

it('keeps the roles a site last reported', function (): void {
    $install = jobInstall();
    sendEvents($install, [sampleEvent(['blog_id' => 1, 'roles' => ['x' => 'editor']]), sampleEvent(['blog_id' => 2, 'roles' => ['author']])]);

    expect(rosterAccount()->roles_by_blog)->toBe([1 => ['editor'], 2 => ['author']]);

    sendEvents($install, [sampleEvent(['event' => 'user.deleted', 'blog_id' => 1, 'roles' => ['subscriber']])]);

    expect(rosterAccount()->rolesFor(1))->toBe(['editor'])
        ->and(rosterAccount()->deleted_in_wp_at)->not->toBeNull();

    sendEvents($install, [sampleEvent(['event' => 'user.removed_from_site', 'blog_id' => 1, 'roles' => ['subscriber']])]);

    expect(rosterAccount()->roles_by_blog)->toBe([2 => ['author']]);
});

it('removes nothing from an account with no roles', function (): void {
    $event = sampleEvent(['event' => 'user.removed_from_site']);
    unset($event['roles']);
    sendEvents(jobInstall(), [$event]);

    expect(rosterAccount()->roles_by_blog)->toBe([]);
});

it('grants and revokes super admin by those events alone', function (): void {
    $install = jobInstall();
    sendEvents($install, [sampleEvent(['event' => 'superadmin.granted'])]);
    sendEvents($install, [sampleEvent()]);

    expect(rosterAccount()->is_super_admin)->toBeTrue();

    sendEvents($install, [sampleEvent(['event' => 'superadmin.revoked'])]);

    expect(rosterAccount()->is_super_admin)->toBeFalse();
});

it('links a login to its session, and marks only a logout as the reason it ended', function (): void {
    $install = jobInstall();
    $token = str_repeat('d', 64);
    $session = Session::create(['install_id' => $install->id, 'token_hash' => $token, 'first_seen_at' => now(), 'last_census_at' => now(), 'ended_at' => now(), 'end_reason' => 'destroyed']);
    $uuid = (string) Str::uuid();

    sendEvents($install, [sampleEvent(['event_id' => strtoupper($uuid), 'meta' => ['session' => $token]])]);

    expect($session->fresh()->login_event_id)->toBe(Event::query()->sole()->id)
        ->and($session->fresh()->end_reason)->toBe('destroyed');

    sendEvents($install, [sampleEvent(['event' => 'logout', 'meta' => ['session' => $token]])]);

    expect($session->fresh()->end_reason)->toBe('logout');
});

it("finds a session's login and logout through an index, not by reading every event of the install", function (): void {
    $install = jobInstall();
    $old = str_repeat('e', 64);
    Session::create(['install_id' => $install->id, 'token_hash' => $old, 'first_seen_at' => now()->subHour(), 'last_census_at' => now()->subHour()]);
    $queries = [];
    DB::listen(function (QueryExecuted $q) use (&$queries): void {
        if (str_contains($q->sql, 'from "events"') && str_contains($q->sql, "->>'session'")) {
            $queries[] = [$q->sql, $q->bindings];
        }
    });

    // An install with a history: on a near-empty table the planner may pick any index, or none.
    sendEvents($install, [sampleEvent()]);
    $first = Event::query()->sole();
    DB::insert("insert into events (event_uuid, install_id, site_id, batch_id, event, event_class, occurred_at, received_at, meta) select gen_random_uuid(), install_id, site_id, batch_id, case when g % 2 = 0 then 'login.success' else 'logout' end, event_class, occurred_at, received_at, jsonb_build_object('session', md5(g::text)) from events cross join generate_series(1, 5000) g where id = ?", [$first->id]);
    DB::statement('analyze events');

    sendCensus($install, [sampleSession(['token_hash' => str_repeat('f', 64)])]);
    $plans = array_map(fn (array $q): string => implode("\n", array_column(DB::select('explain '.$q[0], $q[1]), 'QUERY PLAN')), $queries);

    expect($plans)->toHaveCount(2)
        ->each->toContain('events_session_lookup');
});

// ---- Census ----

it('stores a session it has not seen before', function (): void {
    $install = jobInstall();
    $sent = sampleSession(['is_super_admin' => true, 'roles_by_blog' => ['2' => 'author', '07' => ['x' => 'editor']]]);
    sendCensus($install, [$sent]);
    $session = Session::query()->sole();

    expect($session->only(['user_login', 'ip', 'user_agent', 'ua_family', 'ua_os', 'token_hash']))->toBe([
        'user_login' => 'rmarlowe', 'ip' => '198.51.100.7', 'user_agent' => $sent['user_agent'], 'ua_family' => 'Chrome', 'ua_os' => 'Windows', 'token_hash' => $sent['token_hash'],
    ])
        ->and($session->login_at->timestamp)->toBe(now()->subHour()->timestamp)
        ->and($session->account_id)->toBe(rosterAccount()->id)
        ->and(rosterAccount()->roles_by_blog)->toBe([2 => ['author'], 7 => ['editor']])
        ->and(rosterAccount()->is_super_admin)->toBeTrue();
});

it('reads a session that leaves out what it may', function (): void {
    $sent = sampleSession();
    unset($sent['user_login'], $sent['user_email_hash'], $sent['roles_by_blog'], $sent['is_super_admin'], $sent['last_seen_at'], $sent['login_at']);
    $batch = sendCensus(jobInstall(), [$sent]);

    expect(rosterAccount()->only(['is_super_admin', 'roles_by_blog', 'last_seen_at']))->toBe(['is_super_admin' => false, 'roles_by_blog' => [], 'last_seen_at' => null])
        ->and(Session::query()->sole()->only(['user_login', 'login_at', 'last_seen_at']))->toBe(['user_login' => null, 'login_at' => null, 'last_seen_at' => null])
        ->and([$batch->status, $batch->payload, $batch->processed_at->timestamp])->toBe(['processed', null, now()->timestamp]);
});

it('only moves a last-seen time forward', function (): void {
    $install = jobInstall();
    $sent = sampleSession(['last_seen_at' => null]);
    sendCensus($install, [$sent], now()->subMinutes(4));

    expect([rosterAccount()->last_seen_at, Session::query()->sole()->last_seen_at])->toBe([null, null]);

    foreach ([[3, 3], [2, 2], [10, 2], [null, 2]] as $i => [$given, $kept]) {
        sendCensus($install, [['last_seen_at' => $given === null ? null : stamp(now()->subMinutes($given))] + $sent], now()->subSeconds(100 - $i));

        expect(rosterAccount()->last_seen_at->timestamp)->toBe(now()->subMinutes($kept)->timestamp)
            ->and(Session::query()->sole()->last_seen_at->timestamp)->toBe(now()->subMinutes($kept)->timestamp);
    }
});

it('counts the people active in the five minutes before the census', function (): void {
    sendCensus(jobInstall(), [
        sampleSession(['user_id' => 12, 'last_seen_at' => stamp(now()->subMinutes(5))]),
        sampleSession(['user_id' => 12, 'last_seen_at' => stamp(now())]),
        sampleSession(['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null, 'last_seen_at' => stamp(now()->subSeconds(301))]),
        sampleSession(['user_id' => 15, 'user_login' => 'nadeyemi', 'user_email_hash' => null, 'last_seen_at' => stamp(now())]),
        sampleSession(['user_id' => 14, 'user_login' => 'jlin', 'user_email_hash' => null, 'last_seen_at' => null]),
        sampleSession(['user_id' => 16, 'user_login' => 'dsantos', 'user_email_hash' => null, 'last_seen_at' => stamp(now())]),
    ]);

    expect(ActivitySample::query()->sole()->only(['open_sessions', 'active_5m']))->toBe(['open_sessions' => 6, 'active_5m' => 3]);
});

it('keeps the newest census time, and gives a session the account a census names', function (): void {
    $install = jobInstall();
    $sent = sampleSession();
    sendCensus($install, [$sent], now()->subMinutes(5));
    sendCensus($install, [['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null] + $sent], now()->subMinute());

    expect(Session::query()->sole()->account_id)->toBe(rosterAccount(13)->id)
        ->and(Session::query()->sole()->last_census_at->timestamp)->toBe(now()->subMinute()->timestamp);

    sendCensus($install, [$sent], now()->subMinutes(3));

    expect(Session::query()->sole()->last_census_at->timestamp)->toBe(now()->subMinute()->timestamp);
});

it('reopens an ended session only on the newest census', function (): void {
    $install = jobInstall();
    $sent = sampleSession();
    sendCensus($install, [$sent], now()->subMinutes(10));
    sendCensus($install, [], now()->subMinutes(5));

    expect(Session::query()->sole()->end_reason)->toBe('destroyed');

    sendCensus($install, [$sent], now()->subMinutes(7));

    expect(Session::query()->sole()->ended_at)->not->toBeNull();

    sendCensus($install, [$sent], now()->subMinute());

    expect(Session::query()->sole()->only(['ended_at', 'end_reason']))->toBe(['ended_at' => null, 'end_reason' => null]);
});

// ---- Roster ----

it('reads a roster row that gives only a user id', function (): void {
    $install = jobInstall();
    $batch = sendRoster($install, [bareRow()]);

    expect(rosterAccount()->only(['is_super_admin', 'roles_by_blog', 'unfiltered_html_blogs', 'app_password_count', 'app_password_last_used_at', 'last_login_at']))
        ->toBe(['is_super_admin' => false, 'roles_by_blog' => [], 'unfiltered_html_blogs' => [], 'app_password_count' => 0, 'app_password_last_used_at' => null, 'last_login_at' => null])
        ->and([$batch->status, $batch->payload, $batch->processed_at->timestamp])->toBe(['processed', null, now()->timestamp]);
});

it('stores what a roster row gives', function (): void {
    $install = jobInstall();
    $taken = now()->subMinute();
    sendRoster($install, [bareRow(['user_id' => 12])], takenAt: now()->subHour());
    rosterAccount()->forceFill(['deleted_in_wp_at' => now()->subMinutes(30)])->save();
    $id = (string) Str::uuid();
    sendRoster($install, [bareRow([
        'is_super_admin' => true, 'roles_by_blog' => ['2' => 'author', '07' => ['x' => 'editor']], 'unfiltered_html_blogs' => ['a' => '3'],
        'app_passwords' => ['count' => 2, 'last_used_at' => stamp(now()->subDay())],
    ])], $id, $taken);
    $account = rosterAccount();

    expect($account->only(['is_super_admin', 'roles_by_blog', 'unfiltered_html_blogs', 'app_password_count', 'deleted_in_wp_at', 'last_roster_id']))
        ->toBe(['is_super_admin' => true, 'roles_by_blog' => [2 => ['author'], 7 => ['editor']], 'unfiltered_html_blogs' => [3], 'app_password_count' => 2, 'deleted_in_wp_at' => null, 'last_roster_id' => $id])
        ->and($account->app_password_last_used_at->timestamp)->toBe(now()->subDay()->timestamp)
        ->and($account->roster_seen_at->timestamp)->toBe($taken->timestamp)
        ->and($install->fresh()->only(['last_roster_id']))->toBe(['last_roster_id' => $id])
        ->and($install->fresh()->last_roster_at->timestamp)->toBe($taken->timestamp);
});

it('reads a single value where a stored roster holds no list', function (): void {
    sendRoster(jobInstall(), [bareRow(['roles_by_blog' => 'editor', 'unfiltered_html_blogs' => '3'])]);

    expect(rosterAccount()->only(['roles_by_blog', 'unfiltered_html_blogs']))->toBe(['roles_by_blog' => [['editor']], 'unfiltered_html_blogs' => [3]]);
});

it('keeps the later of two last logins', function (): void {
    $install = jobInstall();
    sendRoster($install, [bareRow(['last_login_at' => stamp(now()->subDay())])]);
    sendRoster($install, [bareRow(['last_login_at' => stamp(now()->subDays(2))])]);
    sendRoster($install, [bareRow()]);

    expect(rosterAccount()->last_login_at->timestamp)->toBe(now()->subDay()->timestamp);
});

it('writes an account no second time for the same roles', function (string $kind): void {
    $install = jobInstall();
    // The stored payload returns "3" before "02": jsonb puts shorter keys first.
    $roles = ['3' => ['author'], '02' => ['editor']];
    $id = (string) Str::uuid();
    $send = fn (): Batch => $kind === 'census'
        ? sendCensus($install, [sampleSession(['roles_by_blog' => $roles, 'last_seen_at' => null, 'token_hash' => str_repeat('e', 64)])])
        : sendRoster($install, [bareRow(['roles_by_blog' => $roles])], $id);
    $send();

    $sql = statements($send);

    expect(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'update "accounts"') && str_contains($s, '"roles_by_blog"'))))->toBe([]);
})->with(['census', 'roster']);

it('locks the install while it applies a page', function (): void {
    $install = jobInstall();
    $sql = statements(fn (): Batch => sendRoster($install, [bareRow()]));

    expect(array_values(array_filter($sql, fn (string $s): bool => str_contains($s, 'from "installs"') && str_ends_with($s, 'for no key update'))))->toHaveCount(1);
});

it('names a person still called by their login, or not named at all', function (?string $current, ?string $given, ?string $named): void {
    $install = jobInstall();
    sendRoster($install, [bareRow(['user_login' => 'rmarlowe'])]);
    $identity = Identity::query()->findOrFail(rosterAccount()->identity_id);
    $identity->forceFill(['display_name' => $current])->save();

    sendRoster($install, [bareRow(['user_login' => 'rmarlowe', 'display_name' => $given])]);

    expect($identity->fresh()->display_name)->toBe($named);
})->with([
    'by login' => ['rmarlowe', 'Rae Marlowe', 'Rae Marlowe'],
    'not named' => [null, 'Rae Marlowe', 'Rae Marlowe'],
    'already named' => ['R. Marlowe', 'Rae Marlowe', 'R. Marlowe'],
    'given an empty name' => ['rmarlowe', '', 'rmarlowe'],
    'given none' => ['rmarlowe', null, 'rmarlowe'],
]);

it('marks no one deleted for an older roster that finishes late, unless it is the one already applied', function (): void {
    $install = jobInstall();
    $newer = (string) Str::uuid();
    sendRoster($install, [bareRow()], $newer, now()->subMinutes(5));
    rosterAccount()->forceFill(['first_seen_at' => now()->subDay()])->save();

    sendRoster($install, [], null, now()->subMinutes(10));
    sendRoster($install, [], null, now()->subMinutes(5));

    expect(rosterAccount()->deleted_in_wp_at)->toBeNull()
        ->and($install->fresh()->last_roster_id)->toBe($newer);

    // The same roster again, sent in capitals.
    rosterAccount()->forceFill(['last_roster_id' => null])->save();
    sendRoster($install, [], strtoupper($newer), now()->subMinutes(5));

    expect(rosterAccount()->deleted_in_wp_at->timestamp)->toBe(now()->subMinutes(5)->timestamp);
});

// ---- Retention ----

it('allows an hour for retention', function (): void {
    expect((new ApplyRetention)->timeout)->toBe(3600);
});

it('reports every rule by name, and records a run without a person or a target', function (): void {
    Log::spy();

    $counts = (new ApplyRetention)->handle();
    $audit = DashboardAudit::query()->where('action', 'retention')->sole();

    expect(array_keys($counts))->toBe([
        'authentication_identity_events', 'other_events', 'event_raw_ips', 'session_raw_ips', 'sessions',
        'failed_batch_payloads', 'health_pings', 'activity_samples', 'batches',
    ])
        ->and([$audit->user_id, $audit->target])->toBe([null, null]);
    Log::shouldHaveReceived('info')->once()->with('Roll Call retention applied', $counts);
});

it('writes and logs nothing on a dry run', function (): void {
    Log::spy();

    new ApplyRetention(dryRun: true)->handle();

    expect(DashboardAudit::query()->count())->toBe(0);
    Log::shouldNotHaveReceived('info');
});

it('works through more rows than one chunk holds', function (): void {
    config(['rollcall.retention.chunk' => 2]);
    $install = jobInstall();
    foreach (range(1, 5) as $n) {
        HealthPing::create(['install_id' => $install->id, 'received_at' => now()->subDays(31)]);
    }

    expect((new ApplyRetention)->handle()['health_pings'])->toBe(5)
        ->and(HealthPing::query()->count())->toBe(0);
});

it('takes 5000 rows at a time unless told otherwise', function (): void {
    $retention = (array) config('rollcall.retention');
    unset($retention['chunk']);
    config(['rollcall.retention' => $retention]);

    $sql = statements(fn (): array => (new ApplyRetention)->handle());

    expect(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'delete from health_pings'))))->toHaveCount(1)
        ->and(implode("\n", $sql))->toContain('limit 5000)')
        ->and(implode("\n", $sql))->not->toContain('limit 4999)')
        ->and(implode('
', $sql))->not->toContain('limit 5001)');
});

// ---- Signals and digests ----

/** A signal engine that finds nothing, noting how far back each run looks and then doing $during. */
function watchedEngine(array &$looked, ?Closure $during = null, array $failed = []): void
{
    test()->mock(SignalEngine::class)->shouldReceive('run')
        ->andReturnUsing(function (?Carbon $now = null, ?Carbon $backfillFrom = null, ?Carbon $receivedFrom = null) use (&$looked, $during, $failed): array {
            $looked[] = $receivedFrom?->toIso8601ZuluString();

            return ['created' => $during instanceof Closure ? $during() : [], 'touched' => 0, 'failed' => $failed];
        });
}

function urgent(array $about = []): Signal
{
    return Signal::create($about + [
        'kind' => 'privilege_escalation', 'weight' => 6, 'fingerprint' => uniqid('f', true), 'evidence' => 'Rae was made an administrator.',
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
}

it('sends the alerts for what the signal run raised, and notes that it finished', function (): void {
    $this->freezeSecond();
    Mail::fake();
    $looked = [];
    $found = null;
    watchedEngine($looked, function () use (&$found): array {
        // Findings from events that came in late: the older is past sending.
        return $found ??= [urgent(['last_seen_at' => now()->subDays(7)]), urgent(['last_seen_at' => now()->subDays(7)->subSecond()])];
    });
    $started = now();

    runJob(new ComputeSignals);

    Mail::assertSent(AlertMail::class, 1);
    expect(AlertNotification::query()->count())->toBe(2)
        ->and($looked)->toBe([null])
        ->and(Heartbeat::last(Heartbeat::SIGNALS)?->equalTo($started))->toBeTrue()
        ->and([(new ComputeSignals)->timeout, (new ComputeSignals)->uniqueFor])->toBe([600, 600]);
});

it('checks what arrived while it was stopped, once', function (int $minutes, array $expected): void {
    $this->travelTo(Carbon::parse('2026-12-11 18:00:00', 'UTC'));
    Heartbeat::beat(Heartbeat::SIGNALS, now()->subMinutes($minutes));
    $looked = [];
    watchedEngine($looked);

    runJob(new ComputeSignals);
    runJob(new ComputeSignals);

    expect($looked)->toBe([...$expected, null]);
})->with([
    'five minutes' => [5, [null]],
    'thirty minutes' => [30, [null]],
    'a minute more' => [31, [null, '2026-12-11T16:59:00Z']],
    'five hours' => [300, [null, '2026-12-11T12:30:00Z']],
    'ten days' => [14400, [null, '2026-12-10T16:00:00Z']],
]);

it('does not count a run that died as one that finished', function (): void {
    $this->mock(SignalEngine::class)->shouldReceive('run')->andThrow(new RuntimeException('out of memory'));

    expect(fn (): mixed => runJob(new ComputeSignals))->toThrow(RuntimeException::class)
        ->and(Heartbeat::last(Heartbeat::SIGNALS))->toBeNull();
});

it('sends what a run that died had found', function (): void {
    $this->freezeTime();
    Mail::fake();
    Heartbeat::beat(Heartbeat::SIGNALS, now()->subMinutes(5));
    $this->travel(2)->minutes();
    $left = urgent();
    urgent(['kind' => 'off_hours']);
    $this->travel(3)->minutes();
    $looked = [];
    watchedEngine($looked);

    runJob(new ComputeSignals);
    runJob(new ComputeSignals);

    Mail::assertSent(AlertMail::class, 1);
    expect(AlertNotification::query()->sole()->signal_id)->toBe($left->id);
});

it('leaves alone what an earlier run or a backfill found', function (string $created, string $seen, bool $backfill): void {
    $this->freezeTime();
    Mail::fake();
    Heartbeat::beat(Heartbeat::SIGNALS, now()->subMinutes(5));
    urgent(['last_seen_at' => now()->modify($seen), 'backfill' => $backfill])->forceFill(['created_at' => now()->modify($created)])->save();
    $looked = [];
    watchedEngine($looked);

    runJob(new ComputeSignals);

    Mail::assertNothingSent();
})->with([
    'recorded before' => ['-6 minutes', '-6 minutes', false],
    'a backfill under way' => ['-1 minute', '-1 minute', true],
    'more than a week old' => ['-1 minute', '-7 days -1 second', false],
]);

it('sends what a run that died found about an event days old', function (): void {
    $this->freezeTime();
    Mail::fake();
    Heartbeat::beat(Heartbeat::SIGNALS, now()->subMinutes(5));
    $found = urgent(['last_seen_at' => now()->subDays(2)]);
    $looked = [];
    watchedEngine($looked);

    runJob(new ComputeSignals);

    Mail::assertSent(AlertMail::class, 1);
    expect(AlertNotification::query()->sole()->signal_id)->toBe($found->id);
});

it('warns of a rule that fails, once a day', function (): void {
    Mail::fake();
    $looked = [];
    $this->travelTo(Carbon::parse('2026-12-11 18:00:00', 'UTC'));
    watchedEngine($looked, failed: ['off_hours', 'broad_admin']);

    runJob(new ComputeSignals);
    runJob(new ComputeSignals);
    Mail::assertSent(AlertMail::class, 2);
    expect(AlertNotification::query()->orderBy('id')->pluck('dedupe_key')->all())->toBe(['rule:off_hours:2026-12-11', 'rule:broad_admin:2026-12-11']);
    Mail::assertSent(AlertMail::class, fn (AlertMail $m): bool => $m->subjectLine === '[Roll Call] An alert rule is failing: off_hours'
        && str_contains($m->body, 'The rule "off_hours" stopped with an error'));

    $this->travel(1)->days();
    Heartbeat::beat(Heartbeat::SIGNALS, now());
    runJob(new ComputeSignals);
    Mail::assertSent(AlertMail::class, 4);
});

it('sends a digest to the alert addresses, and none when there are none', function (mixed $emails, int $sent): void {
    config(['rollcall.alerts.emails' => $emails]);
    Mail::fake();

    runJob(new SendDigest('weekly'));

    Mail::assertSent(DigestMail::class, $sent);
})->with([
    'one address' => [['ops@example.org'], 1],
    'none' => [[], 0],
    'unset' => [null, 0],
]);

// ---- A roster that arrives after a newer one ----

/** A row as an older roster would have it: administrator, super admin, and an old login. */
function olderRow(int $user, array $extra = []): array
{
    return $extra + [
        'user_id' => $user, 'user_login' => 'old'.$user, 'user_email_hash' => str_repeat('a', 64), 'display_name' => 'Old Name',
        'roles_by_blog' => ['1' => ['administrator']], 'is_super_admin' => true, 'app_passwords' => ['count' => 3],
    ];
}

function newerRow(int $user): array
{
    return [
        'user_id' => $user, 'user_login' => 'new'.$user, 'user_email_hash' => str_repeat('b', 64),
        'roles_by_blog' => ['1' => ['subscriber']], 'is_super_admin' => false,
    ];
}

function accountState(int $user): array
{
    return rosterAccount($user)->only([
        'user_login', 'email_hash', 'identity_id', 'display_name', 'roles_by_blog', 'is_super_admin',
        'app_password_count', 'last_roster_id', 'roster_seen_at', 'deleted_in_wp_at', 'last_login_at',
    ]);
}

it('leaves what a newer roster covered as it was', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12), newerRow(13)]);
    $this->travel(1)->hours();
    sendRoster($install, [newerRow(12)], $newest = (string) Str::uuid(), now()->subMinutes(5));
    $before = [accountState(12), accountState(13)];

    sendRoster($install, [olderRow(12), olderRow(13)], takenAt: now()->subMinutes(10));

    expect([accountState(12), accountState(13)])->toEqual($before)
        ->and($before[1]['deleted_in_wp_at'])->not->toBeNull()
        ->and($install->fresh()->last_roster_id)->toBe($newest);
});

it('keeps a deletion the newer roster did not need to repeat', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(13)]);
    $this->travel(1)->hours();
    rosterAccount(13)->forceFill(['deleted_in_wp_at' => now()->subMinutes(40)])->save();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5));

    sendRoster($install, [olderRow(13)], takenAt: now()->subMinutes(20));

    expect(rosterAccount(13)->deleted_in_wp_at)->not->toBeNull()
        ->and(rosterAccount(13)->user_login)->toBe('new13');
});

it('does not restore an account deleted after it was taken', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subHour());
    rosterAccount()->forceFill(['deleted_in_wp_at' => now()->subMinutes(5)])->save();

    sendRoster($install, [olderRow(12)], takenAt: now()->subMinutes(10));

    expect(rosterAccount()->deleted_in_wp_at)->not->toBeNull()
        ->and(rosterAccount()->user_login)->toBe('new12');
});

it('may still move a last login later, and only later', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12) + ['last_login_at' => stamp(now()->subHours(3))]], takenAt: now()->subMinutes(5));

    sendRoster($install, [olderRow(12, ['last_login_at' => stamp(now()->subHours(2))])], takenAt: now()->subMinutes(10));
    $later = rosterAccount()->last_login_at;
    sendRoster($install, [olderRow(12, ['last_login_at' => stamp(now()->subHours(4))])], takenAt: now()->subMinutes(20));

    expect($later->timestamp)->toBe(now()->subHours(2)->timestamp)
        ->and(rosterAccount()->last_login_at->timestamp)->toBe(now()->subHours(2)->timestamp)
        ->and(rosterAccount()->user_login)->toBe('new12');
});

it('goes on to the next row after one the newer roster covered', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5));

    sendRoster($install, [olderRow(12), olderRow(13)], takenAt: now()->subMinutes(10));

    expect(rosterAccount(13)->user_login)->toBe('old13');
});

it('applies an older roster to an account with no first sighting recorded', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5));
    Account::forceCreate(['install_id' => $install->id, 'wp_user_id' => 13, 'first_seen_at' => null]);

    $batch = sendRoster($install, [olderRow(13)], takenAt: now()->subMinutes(10));

    expect($batch->status)->toBe('processed')
        ->and(rosterAccount(13)->user_login)->toBe('old13');
});

it('keeps the email hash a roster row gives', function (): void {
    $hash = str_repeat('a', 64);
    sendRoster(jobInstall(), [bareRow(['user_email_hash' => $hash])]);

    expect(rosterAccount()->email_hash)->toBe($hash);
});

it('adds an account the newer roster did not list as already deleted', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: $newest = now()->subMinutes(5));

    sendRoster($install, [olderRow(13)], takenAt: now()->subMinutes(10));

    expect(rosterAccount(13)->user_login)->toBe('old13')
        ->and(rosterAccount(13)->deleted_in_wp_at->timestamp)->toBe($newest->timestamp);
});

it('applies to an account the newer roster was too early to judge', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5));
    Account::forceCreate(['install_id' => $install->id, 'wp_user_id' => 13, 'first_seen_at' => now()]);

    sendRoster($install, [olderRow(13)], takenAt: now()->subMinutes(10));

    expect(rosterAccount(13)->user_login)->toBe('old13')
        ->and(rosterAccount(13)->deleted_in_wp_at)->toBeNull();
});

it('leaves what part of a newer roster listed, and does not delete it', function (): void {
    $install = jobInstall();
    sendRoster($install, [olderRow(12), olderRow(13)]);
    $this->travel(1)->hours();
    sendRoster($install, [newerRow(12)], (string) Str::uuid(), now()->subMinutes(5), 1, 2);
    $before = accountState(12);

    // The older roster no longer lists 12, and is complete.
    sendRoster($install, [olderRow(13)], takenAt: now()->subMinutes(10));

    expect(accountState(12))->toEqual($before)
        ->and(rosterAccount(13)->is_super_admin)->toBeTrue();
});

it('applies the next page of the same roster, and then a newer roster', function (): void {
    $install = jobInstall();
    $id = (string) Str::uuid();
    $taken = now()->subMinutes(10);
    sendRoster($install, [olderRow(12)], $id, $taken, 1, 2);
    sendRoster($install, [olderRow(12, ['user_login' => 'again'])], $id, $taken, 2, 2);
    $again = rosterAccount()->user_login;
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5));

    expect($again)->toBe('again')
        ->and(rosterAccount()->user_login)->toBe('new12')
        ->and(rosterAccount()->is_super_admin)->toBeFalse();
});

it('does not take a roster to be newer than itself', function (): void {
    $install = jobInstall();
    $id = (string) Str::uuid();
    $taken = now();
    sendRoster($install, [newerRow(12)], $id, $taken);

    // A page sent again after the roster was complete, listing one more account.
    sendRoster($install, [newerRow(13)], $id, $taken);

    expect(rosterAccount(13)->deleted_in_wp_at)->toBeNull();
});

it('does not let a roster stamped in the future outrank the ones that follow', function (int $pages): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)]);
    $this->travel(1)->hours();
    sendRoster($install, [newerRow(12)], takenAt: now()->addDay(), pages: $pages);
    $this->travel(1)->hours();

    sendRoster($install, [olderRow(12), olderRow(14)]);

    expect(rosterAccount(12)->is_super_admin)->toBeTrue()
        ->and(rosterAccount(14)->deleted_in_wp_at)->toBeNull();
})->with(['complete' => 1, 'one page of two' => 2]);

it('deletes what only an older roster listed once the newer one is complete', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)]);
    $this->travel(1)->hours();
    $newer = (string) Str::uuid();
    $taken = now()->subMinutes(5);
    sendRoster($install, [newerRow(12)], $newer, $taken, 1, 2);

    // Taken before it, and listing an account the hub had not heard of.
    sendRoster($install, [olderRow(13)], takenAt: now()->subMinutes(10));
    sendRoster($install, [newerRow(14)], $newer, $taken, 2, 2);

    expect(rosterAccount(13)->deleted_in_wp_at)->not->toBeNull()
        ->and([rosterAccount(12)->deleted_in_wp_at, rosterAccount(14)->deleted_in_wp_at])->toBe([null, null]);
});

// ---- A census that arrives after a newer one ----

function censusRow(array $extra = []): array
{
    return $extra + [
        'user_id' => 12, 'user_login' => 'new', 'user_email_hash' => str_repeat('b', 64), 'token_hash' => str_repeat('1', 64),
        'roles_by_blog' => ['1' => ['subscriber']], 'is_super_admin' => false,
    ];
}

function olderCensusRow(array $extra = []): array
{
    return censusRow($extra + [
        'user_login' => 'old', 'user_email_hash' => str_repeat('a', 64), 'roles_by_blog' => ['1' => ['administrator']], 'is_super_admin' => true,
    ]);
}

function censusState(int $user = 12): array
{
    return rosterAccount($user)->only(['user_login', 'email_hash', 'identity_id', 'roles_by_blog', 'is_super_admin']);
}

it('leaves an account as a newer census set it', function (): void {
    $install = jobInstall();
    sendCensus($install, [censusRow()], now()->subMinute());
    $before = censusState();

    sendCensus($install, [olderCensusRow(['last_seen_at' => stamp(now()->subMinutes(5))])], now()->subMinutes(5));

    expect(censusState())->toEqual($before)
        ->and(rosterAccount()->last_seen_at->timestamp)->toBe(now()->subMinutes(5)->timestamp);
});

it('still opens and refreshes sessions from an older census, and adds a new account', function (): void {
    $install = jobInstall();
    sendCensus($install, [censusRow()], now()->subMinute());

    sendCensus($install, [
        olderCensusRow(['last_seen_at' => stamp(now()->subMinutes(5))]),
        olderCensusRow(['user_id' => 13, 'token_hash' => str_repeat('2', 64)]),
    ], now()->subMinutes(5));

    $sessions = Session::query()->orderBy('token_hash')->get();
    expect($sessions)->toHaveCount(2)
        ->and($sessions[0]->last_seen_at->timestamp)->toBe(now()->subMinutes(5)->timestamp)
        ->and($sessions[1]->account_id)->toBe(rosterAccount(13)->id)
        ->and(rosterAccount(13)->roles_by_blog)->toBe([1 => ['administrator']])
        ->and(rosterAccount(13)->is_super_admin)->toBeTrue();
});

it('does not move a session back to an account an older census names', function (): void {
    $install = jobInstall();
    sendCensus($install, [censusRow()], now()->subMinute());

    sendCensus($install, [olderCensusRow(['user_id' => 13])], now()->subMinutes(5));

    expect(Session::query()->sole()->account_id)->toBe(rosterAccount(12)->id);
});

it('leaves an account as a newer roster listed it', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinute());
    $before = censusState();

    sendCensus($install, [olderCensusRow()], now()->subMinutes(5));

    expect(censusState())->toEqual($before)
        ->and(Session::query()->sole()->account_id)->toBe(rosterAccount()->id);
});

it('leaves an account as it was for a census older than the newest, with no roster to say so', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('login.success', 20)]);
    sendCensus($install, [], now()->subMinute());

    sendCensus($install, [sampleSession(['user_login' => 'renamed'])], now()->subMinutes(5));

    expect(rosterAccount()->user_login)->toBe('rmarlowe');
});

it('applies a census newer than the roster and the census before it', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(10));
    sendCensus($install, [censusRow()], now()->subMinutes(5));

    sendCensus($install, [olderCensusRow()], now()->subMinute());

    expect(rosterAccount()->is_super_admin)->toBeTrue()
        ->and(rosterAccount()->user_login)->toBe('old');
});

it('does not let a census stamped in the future outrank the ones that follow', function (): void {
    $install = jobInstall();
    sendCensus($install, [censusRow()], now()->addDay());
    $this->travel(1)->minutes();

    sendCensus($install, [olderCensusRow()]);

    expect(rosterAccount()->is_super_admin)->toBeTrue();
});

it('tells apart censuses taken within the same second', function (): void {
    $this->travelTo(Carbon::parse('2026-09-30 17:00:00.700000', 'UTC'));
    $install = jobInstall();
    sendCensus($install, [censusRow()], Carbon::parse('2026-09-30 17:00:00.100000', 'UTC'));

    sendCensus($install, [olderCensusRow()], Carbon::parse('2026-09-30 17:00:00.400000', 'UTC'));

    expect(rosterAccount()->is_super_admin)->toBeTrue();
});

it('locks an install without blocking the rows being inserted for it', function (Closure $send): void {
    $install = jobInstall();

    $sql = statements(fn () => $send($install));

    $locks = array_values(array_filter($sql, fn (string $q): bool => str_contains($q, 'from "installs"') && str_contains($q, ' for ')));
    expect($locks)->toHaveCount(1)
        ->and($locks[0])->toEndWith('for no key update');
})->with([
    'census' => [fn (Install $install): Batch => sendCensus($install, [censusRow()])],
    'roster' => [fn (Install $install): Batch => sendRoster($install, [newerRow(12)])],
]);

it('leaves an account alone for an older census taken within the same second', function (): void {
    $this->travelTo(Carbon::parse('2026-09-30 17:00:00.700000', 'UTC'));
    $install = jobInstall();
    sendCensus($install, [censusRow()], Carbon::parse('2026-09-30 17:00:00.400000', 'UTC'));

    sendCensus($install, [olderCensusRow()], Carbon::parse('2026-09-30 17:00:00.100000', 'UTC'));

    expect(rosterAccount()->is_super_admin)->toBeFalse();
});

// ---- Events that arrive late, or again ----

/** An event for account 12, so many minutes ago. */
function accountEvent(string $name, int $minutes, array $extra = []): array
{
    return sampleEvent($extra + ['event' => $name, 'occurred_at' => stamp(now()->subMinutes($minutes))]);
}

it('does not set the super admin flag back for a late event', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('superadmin.revoked', 1)]);

    sendEvents($install, [accountEvent('superadmin.granted', 60)]);

    expect(rosterAccount()->is_super_admin)->toBeFalse()
        ->and(Event::query()->count())->toBe(2);
});

it('changes no account for an event it already stored', function (): void {
    $install = jobInstall();
    $grant = accountEvent('superadmin.granted', 60, ['user_login' => 'first']);
    sendEvents($install, [$grant]);
    sendEvents($install, [accountEvent('superadmin.revoked', 1, ['user_login' => 'second'])]);
    rosterAccount()->forceFill(['super_admin_as_of' => null, 'roles_by_blog' => [], 'roles_as_of' => null, 'site_roles_as_of' => null])->save();
    $before = rosterAccount()->getAttributes();

    // Sent again with the ID in upper case: the stored copy is still found.
    sendEvents($install, [['event_id' => strtoupper($grant['event_id'])] + $grant]);

    expect(rosterAccount()->getAttributes())->toBe($before)
        ->and(Event::query()->count())->toBe(2);
});

it('applies only once an event listed twice in one batch', function (): void {
    $install = jobInstall();
    $grant = accountEvent('superadmin.granted', 5);

    sendEvents($install, [$grant, ['user_login' => 'again', 'event_id' => strtoupper($grant['event_id'])] + $grant]);

    expect(rosterAccount()->user_login)->toBe('rmarlowe')
        ->and(Event::query()->count())->toBe(1);
});

it('keeps the roles on a site that a later event set, and takes those of another site', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('user.role_changed', 1, ['roles' => ['subscriber']])]);

    sendEvents($install, [accountEvent('user.role_changed', 60, ['roles' => ['administrator']])]);
    sendEvents($install, [accountEvent('user.role_changed', 60, ['roles' => ['author'], 'blog_id' => 2])]);
    // The second site's time is recorded beside the first's, not in its place.
    sendEvents($install, [accountEvent('user.role_changed', 30, ['roles' => ['editor']])]);

    expect(rosterAccount()->roles_by_blog)->toBe([1 => ['subscriber'], 2 => ['author']]);
});

it('does not remove or restore a site for a late event', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('user.role_changed', 1, ['roles' => ['subscriber']])]);
    sendEvents($install, [accountEvent('user.removed_from_site', 60)]);
    $kept = rosterAccount()->roles_by_blog;

    sendEvents($install, [accountEvent('user.removed_from_site', 0)]);
    sendEvents($install, [accountEvent('login.success', 30, ['roles' => ['editor']])]);

    expect($kept)->toBe([1 => ['subscriber']])
        ->and(rosterAccount()->roles_by_blog)->toBe([]);
});

it('keeps the later of two deletions, and takes a late one nothing contradicts', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('user.deleted', 30)]);
    $first = rosterAccount()->deleted_in_wp_at;
    sendEvents($install, [accountEvent('user.deleted', 60)]);

    expect($first->timestamp)->toBe(now()->subMinutes(30)->timestamp)
        ->and(rosterAccount()->deleted_in_wp_at->timestamp)->toBe($first->timestamp);
});

it('does not delete an account a roster listed after the deletion', function (): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5));

    sendEvents($install, [accountEvent('user.deleted', 60)]);

    expect(rosterAccount()->deleted_in_wp_at)->toBeNull();
});

it('does not set back what a later census or roster reported', function (Closure $report): void {
    $install = jobInstall();
    $report($install);
    $before = rosterAccount()->only(['roles_by_blog', 'is_super_admin']);

    sendEvents($install, [accountEvent('superadmin.granted', 60, ['roles' => ['administrator']])]);
    sendEvents($install, [accountEvent('user.removed_from_site', 60, ['blog_id' => 3])]);

    expect(rosterAccount()->only(['roles_by_blog', 'is_super_admin']))->toBe($before);
})->with([
    'census' => [fn (Install $install): Batch => sendCensus($install, [censusRow()], now()->subMinutes(5))],
    'roster' => [fn (Install $install): Batch => sendRoster($install, [newerRow(12)], takenAt: now()->subMinutes(5))],
]);

it('still applies the events of one batch oldest first', function (): void {
    $install = jobInstall();

    sendEvents($install, [accountEvent('superadmin.revoked', 1), accountEvent('superadmin.granted', 60)]);

    expect(rosterAccount()->is_super_admin)->toBeFalse();
});

it('does not let an event stamped in the future outrank the ones that follow', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('superadmin.granted', -1440)]);
    $this->travel(1)->minutes();

    sendEvents($install, [accountEvent('superadmin.revoked', 0)]);

    expect(rosterAccount()->is_super_admin)->toBeFalse();
});

it('stores an event stamped in the future at the time its batch arrived, and one from the past as sent', function (): void {
    $this->freezeTime();
    $install = jobInstall();

    sendEvents($install, [accountEvent('login.success', -1440), accountEvent('logout', 5)]);

    expect(Event::query()->orderBy('batch_position')->get()->map(fn (Event $e): string => $e->occurred_at->format('Y-m-d H:i:s.u'))->all())
        ->toBe([now()->endOfSecond()->format('Y-m-d H:i:s.u'), now()->subMinutes(5)->format('Y-m-d H:i:s.u')])
        ->and(rosterAccount()->last_login_at?->format('Y-m-d H:i:s.u'))->toBe(now()->endOfSecond()->format('Y-m-d H:i:s.u'));
});

it('stores a session signed in or seen in the future at the time of the census, and keeps its expiry', function (): void {
    $this->freezeTime();
    $install = jobInstall();
    $ahead = now()->addDay()->utc()->format('Y-m-d\TH:i:s.u\Z');

    sendCensus($install, [sampleSession(['login_at' => $ahead, 'last_seen_at' => $ahead, 'expires_at' => now()->addDays(3)->utc()->format('Y-m-d\TH:i:s.u\Z')])]);

    $session = Session::query()->sole();
    expect([$session->login_at?->toIso8601String(), $session->last_seen_at?->toIso8601String(), $session->expires_at?->toIso8601String()])
        ->toBe([now()->toIso8601String(), now()->toIso8601String(), now()->addDays(3)->toIso8601String()]);
});

it('stores roster times later than the roster at the time it was taken', function (): void {
    $this->freezeTime();
    $install = jobInstall();
    $ahead = stamp(now()->addYear());

    sendRoster($install, [bareRow(['last_login_at' => $ahead, 'registered_at' => $ahead, 'app_passwords' => ['count' => 1, 'last_used_at' => $ahead]])]);

    $account = rosterAccount();
    expect([$account->last_login_at?->toIso8601String(), $account->registered_at?->toIso8601String(), $account->app_password_last_used_at?->toIso8601String()])
        ->toBe(array_fill(0, 3, now()->toIso8601String()));
});

it('locks the install before it reads which events are stored', function (): void {
    $install = jobInstall();

    $sql = statements(fn (): Batch => sendEvents($install, [accountEvent('login.success', 1)]));

    $lock = array_key_first(array_filter($sql, fn (string $q): bool => str_contains($q, 'from "installs"') && str_ends_with($q, 'for no key update')));
    $read = array_key_first(array_filter($sql, fn (string $q): bool => str_contains($q, '"event_uuid"') && str_starts_with($q, 'select')));
    expect($lock)->not->toBeNull()
        ->and($read)->toBeGreaterThan($lock);
});

it('does not let a census or roster set back what a later event said', function (Closure $report): void {
    $install = jobInstall();
    sendRoster($install, [newerRow(12)], takenAt: now()->subHours(2));
    sendEvents($install, [accountEvent('superadmin.revoked', 1)]);
    sendEvents($install, [accountEvent('user.role_changed', 1, ['roles' => ['author']])]);
    sendEvents($install, [accountEvent('user.removed_from_site', 1, ['blog_id' => 2])]);

    // Taken before those events, and processed after them.
    $report($install, ['roles_by_blog' => ['1' => ['administrator'], '2' => ['editor'], '3' => ['editor']], 'is_super_admin' => true]);
    $after = rosterAccount()->only(['roles_by_blog', 'is_super_admin']);
    sendEvents($install, [accountEvent('superadmin.granted', 3)]);

    expect($after)->toBe(['roles_by_blog' => [1 => ['author'], 3 => ['editor']], 'is_super_admin' => false])
        ->and(rosterAccount()->is_super_admin)->toBeFalse();
})->with([
    'census' => [fn (Install $install, array $state): Batch => sendCensus($install, [censusRow($state)], now()->subMinutes(5))],
    'roster' => [fn (Install $install, array $state): Batch => sendRoster($install, [$state + newerRow(12)], takenAt: now()->subMinutes(5))],
]);

it('takes a later census over what earlier events said', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('user.role_changed', 10, ['roles' => ['author']])]);
    sendEvents($install, [accountEvent('superadmin.granted', 10, ['roles' => ['author']])]);

    sendCensus($install, [censusRow()], now()->subMinute());

    expect(rosterAccount()->only(['roles_by_blog', 'is_super_admin']))->toBe(['roles_by_blog' => [1 => ['subscriber']], 'is_super_admin' => false]);
});

it('saves an account once however many events of a batch name it', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('login.success', 10)]);

    $sql = statements(fn (): Batch => sendEvents($install, [accountEvent('login.success', 3), accountEvent('login.success', 2), accountEvent('login.success', 1)]));

    expect(array_filter($sql, fn (string $q): bool => str_starts_with($q, 'update "accounts"')))->toHaveCount(1)
        ->and(rosterAccount()->last_login_at->timestamp)->toBe(now()->subMinute()->timestamp);
});

it('does not let an older roster set back what a newer census said', function (): void {
    $install = jobInstall();
    sendCensus($install, [censusRow()], now()->subMinute());

    sendRoster($install, [olderRow(12)], takenAt: now()->subMinutes(5));

    expect(rosterAccount()->only(['roles_by_blog', 'is_super_admin']))->toBe(['roles_by_blog' => [1 => ['subscriber']], 'is_super_admin' => false]);
});

it('cuts a login that masking lengthens to fit its column, and stores the rest of the batch', function (): void {
    $install = jobInstall();
    $login = 'a@'.str_repeat('b', 55).'.co';

    $batch = sendEvents($install, [accountEvent('login.success', 2, ['user_login' => $login]), accountEvent('login.success', 1, ['user_id' => 13, 'user_login' => 'tokafor'])]);

    $masked = 'a***@'.str_repeat('b', 55);

    expect([strlen($login), $batch->status])->toBe([60, 'processed'])
        ->and(Event::query()->orderBy('occurred_at')->pluck('user_login')->all())->toBe([$masked, 'tokafor'])
        ->and(rosterAccount()->user_login)->toBe($masked);
});

it('cuts a masked login by characters, not bytes', function (): void {
    $install = jobInstall();
    // The first character of the address is masked; the two-byte ones before it are kept whole.
    $login = str_repeat('é', 50).' a@b.co';

    sendEvents($install, [accountEvent('login.success', 1, ['user_login' => $login])]);

    expect(Event::query()->sole()->user_login)->toBe(str_repeat('é', 50).' a***@b.co');
});

it('keeps the login and email hash that something newer set', function (string $late): void {
    $install = jobInstall();
    $new = ['user_login' => 'new', 'user_email_hash' => str_repeat('a', 64)];
    $old = ['user_login' => 'old', 'user_email_hash' => str_repeat('b', 64)];
    $identity = fn (): ?int => rosterAccount()->identity_id;
    match ($late) {
        'event after an event', 'census after an event', 'roster after an event' => sendEvents($install, [accountEvent('login.success', 5, $new)]),
        'roster after a census' => sendCensus($install, [sampleSession(['user_id' => 12] + $new)], now()->subMinutes(5)),
    };
    $before = $identity();

    match ($late) {
        'event after an event' => sendEvents($install, [accountEvent('login.success', 10, $old)]),
        'census after an event' => sendCensus($install, [sampleSession(['user_id' => 12] + $old)], now()->subMinutes(10)),
        'roster after an event', 'roster after a census' => sendRoster($install, [bareRow(['user_id' => 12] + $old)], takenAt: now()->subMinutes(10)),
    };

    expect([rosterAccount()->user_login, rosterAccount()->email_hash, $identity()])->toBe(['new', str_repeat('a', 64), $before]);
})->with(['event after an event', 'census after an event', 'roster after an event', 'roster after a census']);

it('takes the login and email hash of something current', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('login.success', 10, ['user_login' => 'old', 'user_email_hash' => str_repeat('b', 64)])]);
    sendRoster($install, [bareRow(['user_id' => 12, 'user_login' => 'newer', 'user_email_hash' => str_repeat('c', 64)])], takenAt: now()->subMinutes(5));
    sendEvents($install, [accountEvent('login.success', 1, ['user_login' => 'newest', 'user_email_hash' => str_repeat('d', 64)])]);

    expect([rosterAccount()->user_login, rosterAccount()->email_hash])->toBe(['newest', str_repeat('d', 64)]);
});

it('records the time of a login or hash that says the same again, and takes one that has no time yet', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('login.success', 20, ['user_login' => 'same'])]);
    // Nothing between the two older events and this one changed the login.
    sendEvents($install, [accountEvent('login.success', 5, ['user_login' => 'same'])]);
    sendEvents($install, [accountEvent('login.success', 10, ['user_login' => 'between'])]);

    expect(rosterAccount()->user_login)->toBe('same');

    // An account from before the times were recorded takes what it is told.
    rosterAccount()->forceFill(['user_login_as_of' => null])->save();
    sendEvents($install, [accountEvent('login.success', 30, ['user_login' => 'untimed'])]);

    expect(rosterAccount()->user_login)->toBe('untimed');
});

it('takes a hash from an event that carries no login, and a login from one with no hash', function (): void {
    $install = jobInstall();
    sendEvents($install, [accountEvent('login.success', 5, ['user_login' => 'name', 'user_email_hash' => null])]);
    sendEvents($install, [accountEvent('login.success', 10, ['user_login' => null, 'user_email_hash' => str_repeat('e', 64)])]);

    expect([rosterAccount()->user_login, rosterAccount()->email_hash])->toBe(['name', str_repeat('e', 64)]);
});
