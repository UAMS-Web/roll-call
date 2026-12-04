<?php

use App\Jobs\ApplyRetention;
use App\Jobs\ComputeSignals;
use App\Jobs\DiffSessionCensus;
use App\Jobs\IngestBatch;
use App\Jobs\SendDigest;
use App\Jobs\SyncAccountRoster;
use App\Mail\DigestMail;
use App\Models\Account;
use App\Models\ActivitySample;
use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Identity;
use App\Models\Install;
use App\Models\Session;
use App\Models\Signal;
use App\Services\AccountResolver;
use App\Services\AlertDispatcher;
use App\Services\IpClassifier;
use App\Services\SignalEngine;
use App\Services\UserAgentParser;
use App\Support\EventDigest;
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

function utc(Carbon $at): string
{
    return $at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z');
}

function jobInstall(array $attributes = []): Install
{
    return makeInstall($attributes)[0];
}

/** A batch as the API leaves it for the queue: stored, not yet processed. */
function queued(Install $install, string $stream, ?array $payload, array $extra = []): Batch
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

function ingest(Install $install, array $events): Batch
{
    $batch = queued($install, 'events', envelope(1, ['events' => $events]));
    runJob(new IngestBatch($batch->id));

    return $batch->refresh();
}

function census(Install $install, array $sessions, ?Carbon $takenAt = null, mixed $complete = true): Batch
{
    $batch = queued($install, 'sessions', envelope(1, [
        'census' => ['taken_at' => utc($takenAt ?? now()), 'complete' => $complete],
        'sessions' => $sessions,
    ]));
    runJob(new DiffSessionCensus($batch->id));

    return $batch->refresh();
}

function roster(Install $install, array $accounts, ?string $id = null, ?Carbon $takenAt = null, int $page = 1, int $pages = 1): Batch
{
    $id ??= (string) Str::uuid();
    $batch = queued($install, 'accounts', envelope(1, [
        'roster' => ['id' => $id, 'taken_at' => utc($takenAt ?? now()), 'page' => $page, 'pages' => $pages],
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

function account(int $user = 12): Account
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
    $done = queued($install, $stream, envelope(1), ['status' => 'processed']);
    $empty = queued($install, $stream, null);

    foreach ([(string) Str::ulid(), $done->id, $empty->id] as $id) {
        runJob(new $job($id));
    }

    expect($done->fresh()->only(['status', 'processed_at']))->toBe(['status' => 'processed', 'processed_at' => null])
        ->and($done->fresh()->payload)->not->toBeNull()
        ->and($empty->fresh()->status)->toBe('pending');
})->with('ingest jobs');

it('records a failure by its class, and by its SQL state for the database, never its message', function (string $job, string $stream): void {
    $batch = queued(jobInstall(), $stream, envelope(1));
    $other = queued(jobInstall(['url' => 'https://library.example.org']), $stream, envelope(1));

    new $job($batch->id)->failed(new RuntimeException('rae@example.org'));

    expect($batch->fresh()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'RuntimeException'])
        ->and($batch->fresh()->payload)->not->toBeNull()
        ->and($other->fresh()->status)->toBe('pending');

    $previous = new PDOException('rae@example.org');
    new ReflectionProperty(Exception::class, 'code')->setValue($previous, '23505');
    new $job($batch->id)->failed(new QueryException('pgsql', 'select 1', [], $previous));

    expect($batch->fresh()->error)->toBe(QueryException::class.' (SQLSTATE 23505)');
})->with('ingest jobs');

// ---- Events ----

it('stores each field of an event as sent', function (): void {
    $install = jobInstall();
    $uuid = (string) Str::uuid();
    ingest($install, [sampleEvent([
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
    ingest(jobInstall(), [sampleEvent()]);

    expect(Event::query()->sole()->only(['ua_family', 'ua_os']))->toBe(['ua_family' => 'Safari', 'ua_os' => 'macOS']);
});

it('reads an event that leaves out what it may', function (): void {
    $event = sampleEvent();
    unset($event['user_email_hash'], $event['roles'], $event['request_id'], $event['actor_id'], $event['ip'], $event['meta']);
    ingest(jobInstall(), [$event]);

    expect(Event::query()->sole()->only(['user_email_hash', 'roles', 'request_id', 'actor_id', 'ip']))
        ->toBe(['user_email_hash' => null, 'roles' => [], 'request_id' => null, 'actor_id' => null, 'ip' => null]);
});

it('marks the batch processed and drops what was sent', function (): void {
    $batch = ingest(jobInstall(), [sampleEvent()]);

    expect([$batch->status, $batch->payload, $batch->event_count, $batch->processed_at->timestamp])->toBe(['processed', null, 1, now()->timestamp]);
});

it('applies events oldest first, whatever order they were sent in', function (): void {
    ingest(jobInstall(), [
        sampleEvent(['roles' => ['administrator'], 'occurred_at' => utc(now())]),
        sampleEvent(['roles' => ['author'], 'occurred_at' => utc(now()->subHour())]),
    ]);

    expect(account()->rolesFor(1))->toBe(['administrator']);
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
    $batch = queued($install, 'events', envelope(1, ['events' => [sampleEvent(), sampleEvent()]]));
    $sql = statements(fn () => new IngestBatch($batch->id)->handle($ips, new UserAgentParser, app(AccountResolver::class)));

    expect($ips->described)->toBe(1)
        ->and(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'select * from "sites"'))))->toHaveCount(1);
});

it('inserts events 250 at a time', function (int $events, int $inserts): void {
    $batch = queued(jobInstall(), 'events', envelope(1, ['events' => array_map(fn (): array => sampleEvent(), range(1, $events))]));
    $sql = statements(fn (): mixed => runJob(new IngestBatch($batch->id)));

    expect(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'insert into "events"'))))->toHaveCount($inserts)
        ->and(Event::query()->count())->toBe($events);
})->with([[250, 1], [251, 2]]);

it('moves the last login forward, for a login only', function (): void {
    $install = jobInstall();
    ingest($install, [sampleEvent(['event' => 'post.updated'])]);

    expect(account()->last_login_at)->toBeNull();

    ingest($install, [sampleEvent(['occurred_at' => utc(now()->subHour())])]);
    ingest($install, [sampleEvent(['occurred_at' => utc(now()->subHours(2))])]);
    ingest($install, [sampleEvent(['event' => 'post.updated'])]);

    expect(account()->last_login_at->timestamp)->toBe(now()->subHour()->timestamp);
});

it('keeps the roles a site last reported', function (): void {
    $install = jobInstall();
    ingest($install, [sampleEvent(['blog_id' => 1, 'roles' => ['x' => 'editor']]), sampleEvent(['blog_id' => 2, 'roles' => ['author']])]);

    expect(account()->roles_by_blog)->toBe([1 => ['editor'], 2 => ['author']]);

    ingest($install, [sampleEvent(['event' => 'user.deleted', 'blog_id' => 1, 'roles' => ['subscriber']])]);

    expect(account()->rolesFor(1))->toBe(['editor'])
        ->and(account()->deleted_in_wp_at)->not->toBeNull();

    ingest($install, [sampleEvent(['event' => 'user.removed_from_site', 'blog_id' => 1, 'roles' => ['subscriber']])]);

    expect(account()->roles_by_blog)->toBe([2 => ['author']]);
});

it('removes nothing from an account with no roles', function (): void {
    $event = sampleEvent(['event' => 'user.removed_from_site']);
    unset($event['roles']);
    ingest(jobInstall(), [$event]);

    expect(account()->roles_by_blog)->toBe([]);
});

it('grants and revokes super admin by those events alone', function (): void {
    $install = jobInstall();
    ingest($install, [sampleEvent(['event' => 'superadmin.granted'])]);
    ingest($install, [sampleEvent()]);

    expect(account()->is_super_admin)->toBeTrue();

    ingest($install, [sampleEvent(['event' => 'superadmin.revoked'])]);

    expect(account()->is_super_admin)->toBeFalse();
});

it('links a login to its session, and marks only a logout as the reason it ended', function (): void {
    $install = jobInstall();
    $token = str_repeat('d', 64);
    $session = Session::create(['install_id' => $install->id, 'token_hash' => $token, 'first_seen_at' => now(), 'last_census_at' => now(), 'ended_at' => now(), 'end_reason' => 'destroyed']);
    $uuid = (string) Str::uuid();

    ingest($install, [sampleEvent(['event_id' => strtoupper($uuid), 'meta' => ['session' => $token]])]);

    expect($session->fresh()->login_event_id)->toBe(Event::query()->sole()->id)
        ->and($session->fresh()->end_reason)->toBe('destroyed');

    ingest($install, [sampleEvent(['event' => 'logout', 'meta' => ['session' => $token]])]);

    expect($session->fresh()->end_reason)->toBe('logout');
});

// ---- Census ----

it('stores a session it has not seen before', function (): void {
    $install = jobInstall();
    $sent = sampleSession(['is_super_admin' => true, 'roles_by_blog' => ['2' => 'author', '07' => ['x' => 'editor']]]);
    census($install, [$sent]);
    $session = Session::query()->sole();

    expect($session->only(['user_login', 'ip', 'user_agent', 'ua_family', 'ua_os', 'token_hash']))->toBe([
        'user_login' => 'rmarlowe', 'ip' => '198.51.100.7', 'user_agent' => $sent['user_agent'], 'ua_family' => 'Chrome', 'ua_os' => 'Windows', 'token_hash' => $sent['token_hash'],
    ])
        ->and($session->login_at->timestamp)->toBe(now()->subHour()->timestamp)
        ->and($session->account_id)->toBe(account()->id)
        ->and(account()->roles_by_blog)->toBe([2 => ['author'], 7 => ['editor']])
        ->and(account()->is_super_admin)->toBeTrue();
});

it('reads a session that leaves out what it may', function (): void {
    $sent = sampleSession();
    unset($sent['user_login'], $sent['user_email_hash'], $sent['roles_by_blog'], $sent['is_super_admin'], $sent['last_seen_at'], $sent['login_at']);
    $batch = census(jobInstall(), [$sent]);

    expect(account()->only(['is_super_admin', 'roles_by_blog', 'last_seen_at']))->toBe(['is_super_admin' => false, 'roles_by_blog' => [], 'last_seen_at' => null])
        ->and(Session::query()->sole()->only(['user_login', 'login_at', 'last_seen_at']))->toBe(['user_login' => null, 'login_at' => null, 'last_seen_at' => null])
        ->and([$batch->status, $batch->payload, $batch->processed_at->timestamp])->toBe(['processed', null, now()->timestamp]);
});

it('only moves a last-seen time forward', function (): void {
    $install = jobInstall();
    $sent = sampleSession(['last_seen_at' => null]);
    census($install, [$sent], now()->subMinutes(4));

    expect([account()->last_seen_at, Session::query()->sole()->last_seen_at])->toBe([null, null]);

    foreach ([[3, 3], [2, 2], [10, 2], [null, 2]] as $i => [$given, $kept]) {
        census($install, [['last_seen_at' => $given === null ? null : utc(now()->subMinutes($given))] + $sent], now()->subSeconds(100 - $i));

        expect(account()->last_seen_at->timestamp)->toBe(now()->subMinutes($kept)->timestamp)
            ->and(Session::query()->sole()->last_seen_at->timestamp)->toBe(now()->subMinutes($kept)->timestamp);
    }
});

it('counts the people active in the five minutes before the census', function (): void {
    census(jobInstall(), [
        sampleSession(['user_id' => 12, 'last_seen_at' => utc(now()->subMinutes(5))]),
        sampleSession(['user_id' => 12, 'last_seen_at' => utc(now())]),
        sampleSession(['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null, 'last_seen_at' => utc(now()->subSeconds(301))]),
        sampleSession(['user_id' => 14, 'user_login' => 'jlin', 'user_email_hash' => null, 'last_seen_at' => null]),
    ]);

    expect(ActivitySample::query()->sole()->only(['open_sessions', 'active_5m']))->toBe(['open_sessions' => 4, 'active_5m' => 1]);
});

it('keeps the newest census time, and moves a session to the account that holds it now', function (): void {
    $install = jobInstall();
    $sent = sampleSession();
    census($install, [$sent], now()->subMinutes(5));
    census($install, [['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null] + $sent], now()->subMinute());

    expect(Session::query()->sole()->account_id)->toBe(account(13)->id)
        ->and(Session::query()->sole()->last_census_at->timestamp)->toBe(now()->subMinute()->timestamp);

    census($install, [$sent], now()->subMinutes(3));

    expect(Session::query()->sole()->last_census_at->timestamp)->toBe(now()->subMinute()->timestamp);
});

it('reopens an ended session only on the newest census', function (): void {
    $install = jobInstall();
    $sent = sampleSession();
    census($install, [$sent], now()->subMinutes(10));
    census($install, [], now()->subMinutes(5));

    expect(Session::query()->sole()->end_reason)->toBe('destroyed');

    census($install, [$sent], now()->subMinutes(7));

    expect(Session::query()->sole()->ended_at)->not->toBeNull();

    census($install, [$sent], now()->subMinute());

    expect(Session::query()->sole()->only(['ended_at', 'end_reason']))->toBe(['ended_at' => null, 'end_reason' => null]);
});

// ---- Roster ----

it('reads a roster row that gives only a user id', function (): void {
    $install = jobInstall();
    $batch = roster($install, [bareRow()]);

    expect(account()->only(['is_super_admin', 'roles_by_blog', 'unfiltered_html_blogs', 'app_password_count', 'app_password_last_used_at', 'last_login_at']))
        ->toBe(['is_super_admin' => false, 'roles_by_blog' => [], 'unfiltered_html_blogs' => [], 'app_password_count' => 0, 'app_password_last_used_at' => null, 'last_login_at' => null])
        ->and([$batch->status, $batch->payload, $batch->processed_at->timestamp])->toBe(['processed', null, now()->timestamp]);
});

it('stores what a roster row gives', function (): void {
    $install = jobInstall();
    $taken = now()->subMinute();
    roster($install, [bareRow(['user_id' => 12])], takenAt: now()->subHour());
    account()->forceFill(['deleted_in_wp_at' => now()])->save();
    $id = (string) Str::uuid();
    roster($install, [bareRow([
        'is_super_admin' => true, 'roles_by_blog' => ['2' => 'author', '07' => ['x' => 'editor']], 'unfiltered_html_blogs' => ['a' => '3'],
        'app_passwords' => ['count' => 2, 'last_used_at' => utc(now()->subDay())],
    ])], $id, $taken);
    $account = account();

    expect($account->only(['is_super_admin', 'roles_by_blog', 'unfiltered_html_blogs', 'app_password_count', 'deleted_in_wp_at', 'last_roster_id']))
        ->toBe(['is_super_admin' => true, 'roles_by_blog' => [2 => ['author'], 7 => ['editor']], 'unfiltered_html_blogs' => [3], 'app_password_count' => 2, 'deleted_in_wp_at' => null, 'last_roster_id' => $id])
        ->and($account->app_password_last_used_at->timestamp)->toBe(now()->subDay()->timestamp)
        ->and($account->roster_seen_at->timestamp)->toBe($taken->timestamp)
        ->and($install->fresh()->only(['last_roster_id']))->toBe(['last_roster_id' => $id])
        ->and($install->fresh()->last_roster_at->timestamp)->toBe($taken->timestamp);
});

it('keeps the later of two last logins', function (): void {
    $install = jobInstall();
    roster($install, [bareRow(['last_login_at' => utc(now()->subDay())])]);
    roster($install, [bareRow(['last_login_at' => utc(now()->subDays(2))])]);
    roster($install, [bareRow()]);

    expect(account()->last_login_at->timestamp)->toBe(now()->subDay()->timestamp);
});

it('locks the install while it applies a page', function (): void {
    $install = jobInstall();
    $sql = statements(fn (): Batch => roster($install, [bareRow()]));

    expect(array_values(array_filter($sql, fn (string $s): bool => str_contains($s, 'from "installs"') && str_ends_with($s, 'for update'))))->toHaveCount(1);
});

it('names a person still called by their login, or not named at all', function (?string $current, ?string $given, ?string $named): void {
    $install = jobInstall();
    roster($install, [bareRow(['user_login' => 'rmarlowe'])]);
    $identity = Identity::query()->findOrFail(account()->identity_id);
    $identity->forceFill(['display_name' => $current])->save();

    roster($install, [bareRow(['user_login' => 'rmarlowe', 'display_name' => $given])]);

    expect($identity->fresh()->display_name)->toBe($named);
})->with([
    'by login' => ['rmarlowe', 'Rae Marlowe', 'Rae Marlowe'],
    'not named' => [null, 'Rae Marlowe', 'Rae Marlowe'],
    'already named' => ['R. Marlowe', 'Rae Marlowe', 'R. Marlowe'],
    'given an empty name' => ['rmarlowe', '', 'rmarlowe'],
    'given none' => ['rmarlowe', null, 'rmarlowe'],
]);

it('lets an older roster that finishes late change nothing, unless it is the one already applied', function (): void {
    $install = jobInstall();
    $newer = (string) Str::uuid();
    roster($install, [bareRow()], $newer, now()->subMinutes(5));
    account()->forceFill(['first_seen_at' => now()->subDay()])->save();

    roster($install, [], null, now()->subMinutes(10));
    roster($install, [], null, now()->subMinutes(5));

    expect(account()->deleted_in_wp_at)->toBeNull()
        ->and($install->fresh()->last_roster_id)->toBe($newer);

    // The same roster again, sent in capitals.
    account()->forceFill(['last_roster_id' => null])->save();
    roster($install, [], strtoupper($newer), now()->subMinutes(5));

    expect(account()->deleted_in_wp_at->timestamp)->toBe(now()->subMinutes(5)->timestamp);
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
        ->and(implode("\n", $sql))->not->toContain('limit 4999)', 'limit 5001)');
});

// ---- Signals and digests ----

it('sends the alerts for what the signal run raised', function (): void {
    $signal = new Signal;
    $engine = $this->mock(SignalEngine::class);
    $engine->shouldReceive('run')->once()->withNoArgs()->andReturn(['created' => [$signal], 'touched' => 1]);
    $this->mock(AlertDispatcher::class)->shouldReceive('dispatch')->once()->with([$signal])->andReturn(1);

    runJob(new ComputeSignals);

    expect([(new ComputeSignals)->timeout, (new ComputeSignals)->uniqueFor])->toBe([600, 600]);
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
