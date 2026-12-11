<?php

use App\Http\Controllers\EventExportController;
use App\Http\Middleware\AuditDashboardAccess;
use App\Http\Middleware\AuditLivewireUpdate;
use App\Http\Middleware\RestrictDashboardNetwork;
use App\Ingest\IngestGate;
use App\Models\Account;
use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Identity;
use App\Models\Install;
use App\Models\Site;
use App\Models\User;
use App\Support\Scope;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-30 17:00:00.250', 'UTC'));
});

function ctlStamp(Carbon $at): string
{
    return $at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z');
}

/** @return list<list<string>> */
function ctlCsv(string $csv): array
{
    return array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", rtrim($csv, "\n")));
}

/** The last audit row for an action. */
function ctlAudit(string $action): DashboardAudit
{
    return DashboardAudit::query()->where('action', $action)->latest('id')->firstOrFail();
}

// ---- Accounts export ----

function ctlAccount(Install $install, array $attributes): Account
{
    return Account::forceCreate($attributes + ['install_id' => $install->id, 'first_seen_at' => now(), 'is_super_admin' => true]);
}

it('writes every column of an account, in Central time', function (): void {
    [$install] = makeInstall();
    $identity = Identity::create(['display_name' => '=Rae Marlowe']);
    ctlAccount($install, [
        'identity_id' => $identity->id, 'wp_user_id' => 12, 'user_login' => '+rmarlowe', 'display_name' => '@Rae',
        'roles_by_blog' => ['1' => ['editor', 'author'], '2' => [], '3' => ['administrator']],
        'registered_at' => '2026-01-02 03:00:00+00', 'last_login_at' => '2026-09-01 02:30:00+00',
        'app_password_count' => 2, 'app_password_last_used_at' => '2026-09-02 04:05:00+00',
    ]);
    ctlAccount($install, ['identity_id' => null, 'wp_user_id' => 13, 'user_login' => null, 'display_name' => null, 'roles_by_blog' => null]);
    $install->forceFill(['name' => '-Example Clinic'])->save();

    $response = $this->actingAs(User::factory()->create())->get('/accounts/export?list=super_admins')->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename=roll-call-accounts-super_admins-2026-09-30.csv');

    expect(ctlCsv($response->streamedContent()))->toBe([
        ['person', 'install', 'wp_user_id', 'login', 'display_name', 'roles_by_site', 'super_admin', 'registered', 'last_login', 'app_passwords', 'app_password_last_used'],
        ["'=Rae Marlowe", "'-Example Clinic", '12', "'+rmarlowe", "'@Rae", '1:editor|author 3:administrator', 'yes', '2026-01-01', '2026-08-31 21:30', '2', '2026-09-01 23:05'],
        ['', "'-Example Clinic", '13', '', '', '', 'yes', '', '', '0', ''],
    ]);
});

it('says no for an account that is not a super admin', function (): void {
    [$install] = makeInstall();
    ctlAccount($install, ['wp_user_id' => 12, 'is_super_admin' => false, 'last_login_at' => null]);

    $response = $this->actingAs(User::factory()->create())->get('/accounts/export?list=never')->assertOk();

    expect(ctlCsv($response->streamedContent())[1][6])->toBe('no');
});

it('audits an accounts export with its row count and scope', function (): void {
    [$install] = makeInstall();
    ctlAccount($install, ['wp_user_id' => 12]);
    $this->actingAs($user = User::factory()->create());

    $this->get('/accounts/export?list=super_admins')->assertOk();

    expect(ctlAudit('export')->only(['target', 'detail', 'user_id']))
        ->toEqual(['target' => 'accounts:super_admins', 'detail' => ['rows' => 1, 'scope' => 'all'], 'user_id' => $user->id]);

    $this->withSession([Scope::SESSION_KEY => 'install:'.$install->id])->get('/accounts/export?list=super_admins')->assertOk();

    expect(ctlAudit('export')->detail)->toEqual(['rows' => 1, 'scope' => 'install:'.$install->id]);
});

it('finds no list it does not have', function (string $query): void {
    $this->actingAs(User::factory()->create())->get('/accounts/export'.$query)->assertNotFound();

    expect(DashboardAudit::query()->where('action', 'export')->count())->toBe(0);
})->with(['', '?list=', '?list=everyone', '?list[]=a', '?list[]=never']);

// ---- Events export ----

/** Ships one event, and returns its install and the date range holding it. */
function ctlShip(array $event = []): array
{
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent($event)]]))->assertStatus(202);

    return [$install, 'from=2026-09-01&to=2026-09-30'];
}

/** Another event row like the first, with the columns changed. */
function ctlRow(array $changes): void
{
    $row = (array) DB::table('events')->orderBy('id')->first();
    unset($row['id']);
    DB::table('events')->insert(array_merge($row, ['event_uuid' => (string) Str::uuid()], $changes));
}

it('writes the columns of the events CSV in order', function (): void {
    [, $range] = ctlShip();

    $csv = $this->actingAs(User::factory()->create())->get("/reports/export?format=csv&{$range}")->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="roll-call-events-2026-09-01-to-2026-09-30.csv"');

    expect(ctlCsv($csv->getContent())[0])->toBe(['occurred_at_utc', 'occurred_central', 'install', 'site', 'person', 'login', 'event', 'class', 'object_type', 'object_id', 'object_label', 'ip', 'ip_class', 'ip_hash', 'city', 'browser', 'batch_id', 'batch_body_sha256', 'batch_events_digest', 'row_hash'])
        ->and($csv->headers->get('X-RollCall-CSV-SHA256'))->toBe(hash('sha256', $csv->getContent()));
});

it('keeps a spreadsheet from running any text column', function (): void {
    [$install, $range] = ctlShip();
    $install->forceFill(['name' => '=install'])->save();
    Site::query()->update(['name' => '=site']);
    $account = Account::query()->sole();
    Identity::query()->whereKey($account->identity_id)->update(['display_name' => '=person']);
    ctlRow([
        'user_login' => '=login', 'object_type' => '=type', 'object_id' => '=id', 'object_label' => '=label',
        'geo_city' => '=city', 'geo_region' => null, 'ua_family' => '=browser', 'ua_os' => null,
    ]);

    $rows = ctlCsv($this->actingAs(User::factory()->create())->get("/reports/export?format=csv&{$range}")->getContent());
    $row = array_combine($rows[0], $rows[2]);

    expect(array_intersect_key($row, array_flip(['install', 'site', 'person', 'login', 'object_type', 'object_id', 'object_label', 'city', 'browser'])))->toBe([
        'install' => "'=install", 'site' => "'=site", 'person' => "'=person", 'login' => "'=login",
        'object_type' => "'=type", 'object_id' => "'=id", 'object_label' => "'=label", 'city' => "'=city", 'browser' => "'=browser",
    ]);
});

it('joins a place and a browser from whichever parts there are', function (?string $first, ?string $second, ?string $joined): void {
    [, $range] = ctlShip();
    ctlRow(['geo_city' => $first, 'geo_region' => $second, 'ua_family' => $first, 'ua_os' => $second]);

    $events = $this->actingAs(User::factory()->create())->get("/reports/export?format=json&{$range}")->json('events');

    expect([$events[1]['city'], $events[1]['browser']])->toBe([$joined, $joined]);
})->with([
    ['Little Rock', 'AR', 'Little Rock AR'],
    ['Little Rock', null, 'Little Rock'],
    [null, 'AR', 'AR'],
    [null, null, null],
]);

it('exports an event with no account, and one whose account has no person', function (): void {
    [, $range] = ctlShip();
    ctlRow(['account_id' => null]);
    $this->actingAs(User::factory()->create());

    expect($this->get("/reports/export?format=json&{$range}")->assertOk()->json('events.1.person'))->toBeNull();

    Account::query()->update(['identity_id' => null]);

    expect($this->get("/reports/export?format=json&{$range}")->assertOk()->json('events.0.person'))->toBeNull();
});

it('signs a manifest that states the range, the zone, and who made it', function (): void {
    [, $range] = ctlShip();
    config(['app.url' => 'https://hub.example.org']);
    $this->actingAs($user = User::factory()->create(['email' => 'nhale@example.org']));
    $batch = Batch::query()->sole();

    $manifest = json_decode($this->get("/reports/export?format=json&{$range}")->json('manifest'), true);

    expect($manifest)->toBe([
        'format' => 'json', 'hub' => 'https://hub.example.org', 'from' => '2026-09-01', 'to' => '2026-09-30', 'timezone' => 'America/Chicago',
        'scope' => 'all', 'identity' => null, 'rows' => 1, 'events_sha256' => $manifest['events_sha256'],
        'batches' => [$batch->id.':'.$batch->body_hash], 'events_digests' => [$batch->id.':'.$batch->events_digest],
        'generated_at' => '2026-09-30T17:00:00Z', 'generated_by' => 'nhale@example.org',
    ])
        ->and(ctlAudit('export')->detail)->toEqual([
            'from' => '2026-09-01', 'to' => '2026-09-30', 'identity' => null, 'scope' => 'all', 'rows' => 1, 'events_sha256' => $manifest['events_sha256'],
        ]);
});

it('makes no export, and records none, when the manifest cannot be encoded', function (string $format): void {
    [, $range] = ctlShip();
    config(['app.url' => "https://hub\xB1.example.org"]);

    $this->actingAs(User::factory()->create())->get("/reports/export?format={$format}&{$range}")->assertServerError();

    expect(DashboardAudit::query()->where('action', 'export')->count())->toBe(0);
})->with(['json', 'csv', 'pdf']);

it('writes the JSON export readably', function (): void {
    [, $range] = ctlShip(['object_label' => 'a/b café']);

    $body = $this->actingAs(User::factory()->create())->get("/reports/export?format=json&{$range}")->getContent();

    expect($body)->toContain('"object_label": "a/b café"')
        ->and($body)->toStartWith("{\n    \"manifest\"");
});

it('limits an export to one person and to the picked site, and says so', function (): void {
    [$install, $range] = ctlShip();
    ctlRow(['account_id' => null]);
    $identity = Identity::query()->sole();
    $this->actingAs(User::factory()->create());

    $response = $this->get("/reports/export?format=json&{$range}&identity={$identity->id}")->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="roll-call-events-2026-09-01-to-2026-09-30-person-'.$identity->id.'.json"');

    expect($response->json('events'))->toHaveCount(1)
        ->and(json_decode($response->json('manifest'), true)['identity'])->toBe($identity->id)
        ->and(ctlAudit('export')->detail['identity'])->toBe($identity->id);

    [$other] = makeInstall(['url' => 'https://library.example.org']);
    $scoped = $this->withSession([Scope::SESSION_KEY => 'install:'.$other->id])->get("/reports/export?format=json&{$range}");

    expect($scoped->json('events'))->toBe([])
        ->and(json_decode($scoped->json('manifest'), true)['scope'])->toBe('install:'.$other->id)
        ->and(ctlAudit('export')->detail['scope'])->toBe('install:'.$other->id);
});

it('names the PDF summary as a PDF', function (): void {
    [, $range] = ctlShip();

    $this->actingAs(User::factory()->create())->get("/reports/export?format=pdf&{$range}")->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="roll-call-events-2026-09-01-to-2026-09-30-summary.pdf"');
});

it('refuses a request that does not say what to export', function (string $query, string $field): void {
    $this->actingAs(User::factory()->create())->getJson('/reports/export?'.$query)
        ->assertStatus(422)->assertJsonValidationErrorFor($field);
})->with([
    ['to=2026-09-30&format=csv', 'from'],
    ['from=yesterday&to=2026-09-30&format=csv', 'from'],
    ['from=2026-09-01&format=csv', 'to'],
    ['from=2026-09-01&to=2026-09-30T00&format=csv', 'to'],
    ['from=2026-09-02&to=2026-09-01&format=csv', 'to'],
    ['from=2026-09-01&to=2026-09-30&format=csv&identity=rae', 'identity'],
    ['from=2026-09-01&to=2026-09-30', 'format'],
    ['from=2026-09-01&to=2026-09-30&format=xml', 'format'],
]);

it('reads an empty person as everyone', function (): void {
    [, $range] = ctlShip();

    $this->actingAs(User::factory()->create())->get("/reports/export?format=csv&{$range}&identity=")->assertOk();
});

it('loads each related table once, however many rows there are', function (): void {
    [, $range] = ctlShip();
    ctlRow([]);
    $this->actingAs(User::factory()->create());
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $this->get("/reports/export?format=csv&{$range}")->assertOk();

    foreach (['installs' => 2, 'sites' => 1, 'accounts' => 1, 'identities' => 1] as $table => $reads) {
        expect(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'select * from "'.$table.'" where "'.$table.'"."id"')))->toHaveCount($reads);
    }

    expect(array_filter($sql, fn (string $s): bool => str_contains($s, 'from "events"') && str_ends_with($s, 'limit 200001')))->toHaveCount(1);
});

it('refuses more than 200,000 events', function (): void {
    $refuse = new ReflectionMethod(EventExportController::class, 'refuseTooMany');

    expect($refuse->invoke(null, 200000))->toBeNull()
        ->and(fn (): mixed => $refuse->invoke(null, 200001))->toThrow(function (HttpException $e): void {
            expect([$e->getStatusCode(), $e->getMessage()])->toBe([422, 'More than 200000 events; narrow the date range.']);
        });
});

// ---- Agent API ----

it('answers 500 when the gate gives neither a batch nor a refusal', function (string $stream): void {
    [$install, $key] = makeInstall();
    $this->mock(IngestGate::class)->shouldReceive('admit')->andReturn([null, null, []]);

    signedPost('/api/v1/'.$stream, $install, $key, envelope(1))->assertStatus(500)->assertExactJson(['status' => 'error']);
})->with(['events', 'sessions', 'accounts', 'health']);

it('counts what each batch carried', function (string $stream, array $body, array $stored): void {
    Queue::fake();
    [$install, $key] = makeInstall();

    signedPost('/api/v1/'.$stream, $install, $key, envelope(1, $body))->assertStatus(202);

    expect(Batch::query()->sole()->only(array_keys($stored)))->toBe($stored);
})->with([
    'events' => ['events', fn (): array => ['events' => [sampleEvent(), sampleEvent()]], ['item_count' => 2]],
    'sessions' => ['sessions', fn (): array => ['census' => ['taken_at' => ctlStamp(now()), 'complete' => true], 'sessions' => [sampleSession()]], ['item_count' => 1]],
    'accounts' => ['accounts', fn (): array => ['roster' => ['id' => '0B6F6D4E-7A51-4C7E-9E0B-1B2C3D4E5F60', 'taken_at' => ctlStamp(now()), 'page' => 2, 'pages' => 3], 'accounts' => [['user_id' => 12]]], ['item_count' => 1, 'roster_id' => '0b6f6d4e-7a51-4c7e-9e0b-1b2c3d4e5f60', 'roster_page' => 2, 'roster_pages' => 3]],
]);

it('stores every field a health ping sends', function (): void {
    [$install, $key] = makeInstall();

    $id = signedPost('/api/v1/health', $install, $key, array_merge(envelope(1), [
        'sent_at' => ctlStamp(now()->subMilliseconds(1234567)),
        'wp_version' => '6.8.2', 'php_version' => '8.2.12', 'multisite' => true, 'queue_depth' => 14,
        'oldest_queued_at' => ctlStamp(now()->subHour()), 'last_ship_at' => ctlStamp(now()->subMinute()),
        'last_error' => 'timed out', 'blocklist_version' => 'v7', 'disabled_classes' => ['platform'],
        'sites' => [['blog_id' => 1, 'name' => 'Example Main', 'url' => 'https://clinic.example.org/']],
    ]))->assertStatus(202)->json('batch_id');
    $install->refresh();

    expect($install->only(['agent_version', 'wp_version', 'php_version', 'is_multisite', 'queue_depth', 'last_error', 'blocklist_version', 'disabled_classes']))->toBe([
        'agent_version' => '0.1.0', 'wp_version' => '6.8.2', 'php_version' => '8.2.12', 'is_multisite' => true, 'queue_depth' => 14,
        'last_error' => 'timed out', 'blocklist_version' => 'v7', 'disabled_classes' => ['platform'],
    ])
        ->and((float) $install->clock_skew_seconds)->toBe(1234.567)
        ->and($install->oldest_queued_at->timestamp)->toBe(now()->subHour()->timestamp)
        ->and($install->last_ship_at->timestamp)->toBe(now()->subMinute()->timestamp)
        ->and(Site::query()->sole()->only(['name', 'url']))->toBe(['name' => 'Example Main', 'url' => 'https://clinic.example.org/']);

    $ping = HealthPing::query()->sole();
    expect($ping->only(['agent_version', 'queue_depth', 'last_error']))->toBe(['agent_version' => '0.1.0', 'queue_depth' => 14, 'last_error' => 'timed out'])
        ->and((float) $ping->clock_skew_seconds)->toBe(1234.567);

    $batch = Batch::query()->findOrFail($id);
    expect([$batch->item_count, $batch->status, $batch->processed_at->timestamp])->toBe([1, 'processed', now()->timestamp]);
});

it('stores a ping that leaves out what it may', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/health', $install, $key, envelope(1, ['multisite' => false, 'queue_depth' => 0, 'sites' => [['blog_id' => 1]]]))->assertStatus(202);

    expect($install->refresh()->only(['wp_version', 'php_version', 'last_error', 'blocklist_version', 'oldest_queued_at', 'last_ship_at', 'disabled_classes']))
        ->toBe(['wp_version' => null, 'php_version' => null, 'last_error' => null, 'blocklist_version' => null, 'oldest_queued_at' => null, 'last_ship_at' => null, 'disabled_classes' => null])
        ->and(Site::query()->sole()->only(['name', 'url']))->toBe(['name' => null, 'url' => null])
        ->and(HealthPing::query()->sole()->last_error)->toBeNull();
});

it('takes a body of exactly the size limit', function (): void {
    [$install, $key] = makeInstall();
    $body = json_encode(envelope(1, ['multisite' => false, 'queue_depth' => 0, 'sites' => []]));
    config(['rollcall.ingest.max_body_bytes' => strlen($body)]);

    signedPost('/api/v1/health', $install, $key, $body)->assertStatus(202);

    config(['rollcall.ingest.max_body_bytes' => strlen($body) - 1]);

    signedPost('/api/v1/health', $install, $key, $body)->assertStatus(413);
});

// ---- Middleware ----

it('signs out a disabled user and drops their session', function (): void {
    $user = User::factory()->create(['disabled_at' => now()]);

    $this->actingAs($user)->withSession(['kept' => 'no'])->get('/')->assertRedirect('/login')->assertSessionMissing('kept');

    $this->assertGuest();
});

it('records each page view with its path and query', function (): void {
    $this->actingAs($user = User::factory()->create());

    $this->get('/')->assertOk();

    expect(ctlAudit('view')->only(['target', 'detail', 'user_id']))->toBe(['target' => '/', 'detail' => null, 'user_id' => $user->id]);

    $this->get('/accounts?list=never')->assertOk();

    expect(ctlAudit('view')->only(['target', 'detail']))->toBe(['target' => '/accounts', 'detail' => ['query' => ['list' => 'never']]]);
});

it('records no view without a user', function (): void {
    $request = Request::create('/accounts', 'GET');

    $response = (new AuditDashboardAccess)->handle($request, fn (): ResponseFactory|Response => response('ok'));

    expect($response->getContent())->toBe('ok')
        ->and(DashboardAudit::query()->count())->toBe(0);
});

it('ends a sign-in the second it is older than the limit', function (int $seconds, bool $tooOld): void {
    config(['rollcall.absolute_session_hours' => 2]);
    $request = Request::create('/');
    $request->setLaravelSession(app('session.store'));
    $request->session()->put('rollcall.authenticated_at', now()->getTimestamp() - $seconds);

    expect(AuditDashboardAccess::tooOld($request))->toBe($tooOld);
})->with([[7200, false], [7201, true]]);

/** Runs the Livewire audit over the components, and returns what it recorded. */
function ctlLivewire(mixed $components, ?User $user = null): array
{
    $request = Request::create('/livewire/update', 'POST', ['components' => $components]);
    $request->setUserResolver(fn (): ?User => $user);
    $request->setLaravelSession(app('session.store'));
    (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));

    return DashboardAudit::query()->where('action', 'livewire')->orderBy('id')->get()->map->only(['target', 'detail', 'user_id'])->all();
}

it('records what a component was asked to do', function (): void {
    $rows = ctlLivewire([
        ['calls' => [['method' => '$refresh']]],
        ['snapshot' => json_encode(['memo' => ['name' => 'accounts']]), 'calls' => [['method' => 'sortBy', 'params' => [null, ['a'], str_repeat('x', 150), 4, true, 'sixth']]], 'updates' => ['list' => str_repeat('y', 101), 'filters' => ['a']]],
    ]);

    expect($rows)->toEqual([['target' => 'unknown', 'user_id' => null, 'detail' => ['calls' => ['$refresh']]], ['target' => 'accounts', 'user_id' => null, 'detail' => [
        'calls' => ['sortBy'],
        'params' => ["NULL, [array], '".str_repeat('x', 99).', 4, true'],
        'updates' => ['list' => str_repeat('y', 100), 'filters' => '[complex]'],
    ]]]);
});

it('leaves out of the record what a component did not send', function (array $component, array $detail): void {
    expect(ctlLivewire([$component])[0]['detail'])->toEqual($detail);
})->with([
    'a call with no parameters' => [['calls' => [['method' => 'save']]], ['calls' => ['save']]],
    'a change alone' => [['updates' => ['q' => 'a']], ['updates' => ['q' => 'a']]],
    'a call with no method' => [['calls' => [['params' => []]]], ['calls' => ['']]],
]);

it('reads a single value where Livewire sends a list', function (): void {
    expect(ctlLivewire([['updates' => 'q']])[0]['detail'])->toEqual(['updates' => ['q']])
        ->and(ctlLivewire([['calls' => [['method' => 'go', 'params' => 'now']]]])[1]['detail'])->toEqual(['calls' => ['go'], 'params' => ["'now'"]]);
});

it('fails a request whose calls are not calls', function (): void {
    expect(fn (): array => ctlLivewire([['calls' => 'save']]))->toThrow(InvalidArgumentException::class);
});

it('names a component whose snapshot holds a key no object can have', function (): void {
    $snapshot = '{"memo":{"name":"accounts"},"\u0000x":1}';

    expect(ctlLivewire([['snapshot' => $snapshot, 'calls' => [['method' => 'save']]]])[0]['target'])->toBe('accounts');
});

it('passes on a request whose components are not a list', function (): void {
    expect(ctlLivewire('nothing'))->toBe([['target' => 'unknown', 'detail' => null, 'user_id' => null]]);
});

it('names the user who made a Livewire request', function (): void {
    $user = User::factory()->create();

    expect(ctlLivewire([['calls' => [['method' => 'save']]]], $user)[0]['user_id'])->toBe($user->id);
});

it('allows every address when no network is listed, and refuses an unknown one when some are', function (): void {
    $run = fn (Request $request): string|false => (new RestrictDashboardNetwork)->handle($request, fn (): ResponseFactory|Response => response('ok'))->getContent();
    config(['rollcall.dashboard_allowed_cidrs' => null]);

    expect($run(Request::create('/')))->toBe('ok');

    config(['rollcall.dashboard_allowed_cidrs' => ['192.0.2.0/24']]);
    $unknown = Request::create('/');
    $unknown->server->remove('REMOTE_ADDR');

    expect(fn (): string|false => $run($unknown))->toThrow(HttpException::class, 'Roll Call is only available from the UAMS network.');
});
