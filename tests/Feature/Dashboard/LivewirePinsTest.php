<?php

use App\Livewire\ActiveNow;
use App\Livewire\ActivityFeed;
use App\Livewire\Alerts;
use App\Livewire\BlocklistPage;
use App\Livewire\CurrentlyLoggedIn;
use App\Livewire\FailedLogins;
use App\Livewire\KnownNetworks;
use App\Livewire\MostLogins;
use App\Livewire\MultipleIps;
use App\Livewire\PersonPage;
use App\Livewire\Reports;
use App\Livewire\SiteHealth;
use App\Livewire\SitePage;
use App\Models\Account;
use App\Models\ActivitySample;
use App\Models\BlockedAddress;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\IdentityNote;
use App\Models\Install;
use App\Models\KnownNetwork;
use App\Models\Session;
use App\Models\Signal;
use App\Models\Site;
use App\Models\User;
use App\Services\Blocklist;
use App\Services\IdentityMerger;
use App\Services\IpClassifier;
use App\Support\Scope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    // A Wednesday afternoon in Central time.
    $this->travelTo(Carbon::parse('2026-09-30 19:20:00', 'UTC'));
    config(['rollcall.display_timezone' => 'America/Chicago']);
});

function lwOperator(): User
{
    $user = User::factory()->role('operator')->create();
    test()->actingAs($user);

    return $user;
}

function lwInstall(string $name = 'Example Clinic Network'): Install
{
    return makeInstall(['name' => $name])[0];
}

function lwSite(Install $install, int $blog = 1, ?string $name = 'Example Clinic'): Site
{
    return Site::create(['install_id' => $install->id, 'blog_id' => $blog, 'name' => $name, 'url' => "https://clinic.example.org/{$blog}/"]);
}

function lwPerson(string $name): Identity
{
    return Identity::create(['display_name' => $name]);
}

function lwAccount(Install $install, ?Identity $identity, array $attributes = []): Account
{
    static $user = 100;
    $user++;

    return Account::create($attributes + [
        'install_id' => $install->id, 'identity_id' => $identity?->id, 'wp_user_id' => $user,
        'user_login' => "user{$user}", 'roles_by_blog' => ['1' => ['editor']],
    ]);
}

function lwSession(Install $install, ?Account $account, array $attributes = []): Session
{
    return Session::create($attributes + [
        'install_id' => $install->id, 'account_id' => $account?->id, 'token_hash' => hash('sha256', Str::random(30)),
        'user_login' => $account?->user_login, 'login_at' => now()->subHour(), 'first_seen_at' => now()->subHour(),
        'last_seen_at' => now()->subMinute(), 'last_census_at' => now(),
    ]);
}

function lwSignal(?Identity $identity, array $attributes = []): Signal
{
    return Signal::create($attributes + [
        'identity_id' => $identity?->id, 'kind' => 'concurrent_ips', 'weight' => 5, 'fingerprint' => Str::random(40),
        'evidence' => 'Two addresses at once', 'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subHour(),
    ]);
}

/** Writes event rows straight into the table, all in one batch, and returns nothing. */
function lwEvents(Site $site, array $rows): void
{
    $batch = strtolower((string) Str::ulid());
    DB::table('batches')->insert([
        'id' => $batch, 'install_id' => $site->install_id, 'stream' => 'events', 'sequence' => DB::table('batches')->count() + 1,
        'body_hash' => hash('sha256', $batch), 'signature' => str_repeat('c', 64), 'received_at' => now(), 'status' => 'processed',
    ]);
    $inserts = [];
    foreach ($rows as $row) {
        $inserts[] = array_replace([
            'event_uuid' => (string) Str::uuid(), 'install_id' => $site->install_id, 'site_id' => $site->id, 'batch_id' => $batch,
            'account_id' => null, 'event' => 'login.success', 'event_class' => 'authentication', 'occurred_at' => now()->subHour(),
            'received_at' => now(), 'wp_user_id' => null, 'user_login' => null, 'ip' => '198.51.100.7',
            'ip_hash' => hash('sha256', '198.51.100.7'), 'ip_class' => 'unknown', 'user_agent' => 'Mozilla/5.0',
            'object_label' => null, 'meta' => null,
        ], $row);
    }

    foreach (array_chunk($inserts, 200) as $chunk) {
        DB::table('events')->insert($chunk);
    }
}

function lwFailed(string $username, string $ip = '203.0.113.9', ?Carbon $at = null): array
{
    return [
        'event' => 'login.failed', 'ip' => $ip, 'ip_hash' => hash('sha256', $ip), 'occurred_at' => $at ?? now()->subHour(),
        'meta' => json_encode(['username' => $username]),
    ];
}

/** The relations loaded one row at a time while something ran. */
function lwLazy(Closure $run): array
{
    $lazy = [];
    Model::preventLazyLoading();
    Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) use (&$lazy): void {
        $lazy[] = class_basename($model).'.'.$relation;
    });
    try {
        $run();
    } finally {
        Model::preventLazyLoading(false);
        Model::handleLazyLoadingViolationUsing(null);
    }

    return array_values(array_unique($lazy));
}

/** Which of these relations some model lacks. */
function lwNotLoaded(iterable $models, array $relations): array
{
    $missing = [];
    foreach ($models as $model) {
        foreach ($relations as $relation) {
            if (! $model->relationLoaded($relation)) {
                $missing[$relation] = $relation;
            }
        }
    }

    return array_values($missing);
}

/** Calls a protected or private method of a component. */
function lwCall(object $component, string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod($component, $method)->invoke($component, ...$arguments);
}

function lwOnPage(Testable $component, int $page = 3): Testable
{
    return $component->call('setPage', $page)->assertSet('paginators.page', $page);
}

// ---- what a fresh component holds ----

it('starts each component with these values', function (string $class, array $values): void {
    $component = new $class;

    foreach ($values as $property => $value) {
        expect($component->{$property})->toBe($value);
    }
})->with([
    [ActivityFeed::class, ['person' => '', 'class' => '', 'ipClass' => '', 'event' => '', 'from' => '', 'to' => '', 'search' => '']],
    [Alerts::class, ['ackNote' => '', 'show' => 'open']],
    [BlocklistPage::class, ['cidr' => '', 'days' => 7, 'installId' => '', 'reason' => '']],
    [KnownNetworks::class, ['cidr' => '', 'label' => '', 'notes' => '', 'ipClass' => 'uams']],
    [MostLogins::class, ['days' => 7, 'by' => 'person']],
    [PersonPage::class, ['class' => '', 'note' => '', 'mergeSearch' => '']],
    [Reports::class, ['from' => '', 'to' => '', 'personSearch' => '', 'tab' => 'export']],
    [SitePage::class, ['days' => 30]],
]);

it('offers these periods and account lists', function (): void {
    expect(FailedLogins::PERIODS)->toBe(['24h' => 24, '7d' => 168, '30d' => 720])
        ->and(SitePage::PERIODS)->toBe([7, 30, 90])
        ->and(SitePage::ACCOUNT_LISTS)->toBe(['admins', 'stale120', 'never', 'app_passwords']);
});

// ---- blocking from a failed login or an alert ----

it('says it cannot block an address it no longer has', function (?string $ip): void {
    lwOperator();
    $component = new FailedLogins;

    lwCall($component, 'blockAddress', $ip, 'reason');

    expect($component->blockMessage)->toBe('The raw address is no longer stored (older than 30 days), so it cannot be blocked from here.')
        ->and(BlockedAddress::query()->count())->toBe(0);
})->with([[null], ['']]);

it('refuses a signed-out caller the gate let through', function (string $class, string $method, array $arguments): void {
    Gate::before(fn (?User $user): bool => true);
    $component = new $class;

    try {
        lwCall($component, $method, ...array_map(fn (mixed $a): mixed => $a instanceof Closure ? $a() : $a, $arguments));
        $status = null;
    } catch (HttpException $httpException) {
        $status = $httpException->getStatusCode();
    }

    expect($status)->toBe(403);
})->with([
    'blocking an address' => [FailedLogins::class, 'blockAddress', ['203.0.113.9', 'reason']],
    'removing a block' => [BlocklistPage::class, 'remove', [1, fn () => app(Blocklist::class)]],
    'merging' => [PersonPage::class, 'merge', [1, fn () => app(IdentityMerger::class)]],
    'splitting' => [PersonPage::class, 'split', [1, fn () => app(IdentityMerger::class)]],
]);

it('refuses a signed-out caller adding a block', function (): void {
    Gate::before(fn (?User $user): bool => true);

    Livewire::test(BlocklistPage::class)->set('cidr', '203.0.113.9')->set('reason', 'Guessing')->call('add')->assertForbidden();

    expect(BlockedAddress::query()->count())->toBe(0);
});

it('blocks the source of a burst for seven days, with the start of its evidence', function (): void {
    lwOperator();
    $site = lwSite(lwInstall());
    lwEvents($site, [lwFailed('admin', '203.0.113.9')]);
    $event = DB::table('events')->value('id');
    $evidence = 'A'.str_repeat('b', 298).'CDE';
    $signal = lwSignal(null, ['kind' => 'failed_login_burst', 'evidence' => $evidence, 'context' => ['first_event' => $event]]);

    Livewire::test(Alerts::class)->call('blockSource', $signal->id)
        ->assertSet('blockMessage', 'Blocked 203.0.113.9 for 7 days on every install. Agents pick it up within 5 minutes. Manage it on the Block list page.');
    $block = BlockedAddress::query()->sole();

    expect($block->reason)->toBe('Failed-login burst: A'.str_repeat('b', 298).'C')
        ->and($block->expires_at->timestamp)->toBe(now()->addDays(7)->timestamp);
});

it('looks for event zero when a burst names no event, and says it has no address', function (): void {
    lwOperator();
    $signal = lwSignal(null, ['kind' => 'failed_login_burst', 'context' => []]);
    $looked = [];
    DB::listen(function ($query) use (&$looked): void {
        if (str_contains($query->sql, 'from "events"')) {
            $looked[] = $query->bindings;
        }
    });

    Livewire::test(Alerts::class)->call('blockSource', $signal->id)
        ->assertSet('blockMessage', 'The raw address is no longer stored (older than 30 days), so it cannot be blocked from here.');

    expect($looked)->toBe([[0]]);
});

// ---- acknowledge, snooze, ticket ----

it('acknowledges a signal with its note, and ends a snooze', function (string $typed, ?string $note): void {
    $user = lwOperator();
    $signal = lwSignal(null, ['kind' => 'platform_change', 'snoozed_until' => now()->subDay()]);

    Livewire::test(Alerts::class)->set('ackNote', $typed)->call('acknowledge', $signal->id)->assertHasNoErrors()->assertSet('ackNote', '');
    $signal->refresh();
    $audit = DashboardAudit::query()->where('action', 'signal_ack')->sole();

    expect([$signal->acknowledged_by, $signal->acknowledged_at->timestamp, $signal->acknowledged_note, $signal->snoozed_until])
        ->toBe([$user->id, now()->timestamp, $note, null])
        ->and($audit->target)->toBe('signal:'.$signal->id)
        ->and($audit->detail)->toEqual(['kind' => 'platform_change', 'note' => $note]);
})->with([
    'a note' => ['  Expected work  ', 'Expected work'],
    'only spaces' => ['   ', null],
]);

it('takes a note of a thousand characters and no more', function (): void {
    lwOperator();
    $signal = lwSignal(null);

    Livewire::test(Alerts::class)->set('ackNote', str_repeat('a', 1001))->call('acknowledge', $signal->id)->assertHasErrors(['ackNote' => 'max']);
    expect($signal->refresh()->acknowledged_at)->toBeNull();
    Livewire::test(Alerts::class)->set('ackNote', str_repeat('a', 1000))->call('acknowledge', $signal->id)->assertHasNoErrors();
});

it('snoozes for one, seven or thirty days, and for one when asked anything else', function (int $asked, int $days): void {
    lwOperator();
    $signal = lwSignal(null, ['kind' => 'platform_change']);

    Livewire::test(Alerts::class)->call('snooze', $signal->id, $asked);
    $audit = DashboardAudit::query()->where('action', 'signal_snooze')->sole();

    expect($signal->refresh()->snoozed_until->timestamp)->toBe(now()->addDays($days)->timestamp)
        ->and($audit->target)->toBe('signal:'.$signal->id)
        ->and($audit->detail)->toEqual(['kind' => 'platform_change', 'days' => $days]);
})->with([[1, 1], [7, 7], [30, 30], [0, 1], [2, 1], [5, 1], [6, 1], [8, 1], [29, 1], [31, 1]]);

it('lets only an operator snooze, remove a block or a network, mark Web Services, or split', function (): void {
    $signal = lwSignal(null);
    $block = app(Blocklist::class)->add('203.0.113.9', 7, 'x', User::factory()->create());
    $network = KnownNetwork::create(['cidr' => '192.0.2.0/24', 'label' => 'Office', 'ip_class' => 'uams']);
    $person = lwPerson('Noor Hale');
    $account = lwAccount(lwInstall(), $person);
    $this->actingAs(User::factory()->role('reviewer')->create());

    Livewire::test(Alerts::class)->call('snooze', $signal->id, 7)->assertForbidden();
    Livewire::test(BlocklistPage::class)->call('remove', $block->id)->assertForbidden();
    Livewire::test(KnownNetworks::class)->call('remove', $network->id)->assertForbidden();
    Livewire::test(PersonPage::class, ['identity' => $person])->call('toggleWebServices')->assertForbidden();
    Livewire::test(PersonPage::class, ['identity' => $person])->call('split', $account->id)->assertForbidden();

    expect($signal->refresh()->snoozed_until)->toBeNull()
        ->and($block->refresh()->removed_at)->toBeNull()
        ->and(KnownNetwork::query()->count())->toBe(1)
        ->and($person->refresh()->is_web_services)->toBeFalsy();
});

it('shows and hides the ticket text, auditing only when it is shown', function (): void {
    lwOperator();
    $signal = lwSignal(null);

    $component = Livewire::test(Alerts::class)->call('ticket', $signal->id)->assertSet('ticketFor', $signal->id);
    // Recorded when the ticket is opened, not when it is closed.
    expect(DashboardAudit::query()->where('action', 'signal_ticket')->count())->toBe(1);
    $component->call('ticket', $signal->id)->assertSet('ticketFor', null);

    expect(DashboardAudit::query()->where('action', 'signal_ticket')->pluck('target')->all())->toBe(['signal:'.$signal->id]);
});

// ---- the session tables ----

it('sorts by each column it offers, from the first page', function (string $column): void {
    lwOperator();

    lwOnPage(Livewire::test(CurrentlyLoggedIn::class)->set('expanded'))->call('sortBy', 'nonsense')->assertSet('sort', 'last_seen_at')
        ->assertSet('paginators.page', 3)->call('sortBy', $column)->assertSet('sort', $column)->assertSet('paginators.page', 1);
})->with(['last_seen_at', 'login_at', 'user_login', 'ip_class']);

it("loads each session's install, sites, account and person with the rows", function (): void {
    lwOperator();
    foreach (['Noor Hale', 'Tunde Okafor'] as $i => $name) {
        $install = lwInstall("Install {$i}");
        lwSite($install);
        lwSession($install, lwAccount($install, lwPerson($name)));
    }

    expect(lwLazy(function (): void {
        foreach (lwCall(new CurrentlyLoggedIn, 'sessionQuery')->get() as $session) {
            $session->install->sites->count();
            $session->account->identity->label();
        }
    }))->toBe([]);
});

it("sums each person's open signals and names each label once", function (): void {
    lwOperator();
    $install = lwInstall();
    $noor = lwPerson('Noor Hale');
    lwSession($install, lwAccount($install, $noor));
    lwSession($install, lwAccount($install, $noor));
    lwSession($install, lwAccount($install, null));
    lwSignal($noor, ['weight' => 5]);
    lwSignal($noor, ['weight' => 3]);
    lwSignal($noor, ['weight' => 2, 'kind' => 'off_hours']);
    $expected = [$noor->id => ['score' => 10, 'labels' => [Signal::LABELS['concurrent_ips'], Signal::LABELS['off_hours']]]];

    Livewire::test(CurrentlyLoggedIn::class)
        ->assertViewHas('signals', $expected)
        ->assertViewHas('events', fn ($events): bool => $events->all() === [])
        ->assertViewHas('sessions', fn ($sessions): bool => $sessions->perPage() === 50);
    Livewire::test(ActiveNow::class)
        ->assertViewHas('signals', $expected)
        ->assertViewHas('events', fn ($events): bool => $events->all() === [])
        ->assertViewHas('sessions', fn ($sessions): bool => $sessions->perPage() === 50);
});

it("asks for each person's signals once, and not at all when no session has a person", function (): void {
    $install = lwInstall();
    $noor = lwPerson('Noor Hale');
    $sessions = [lwSession($install, lwAccount($install, $noor)), lwSession($install, lwAccount($install, $noor))];
    $nobody = [lwSession($install, lwAccount($install, null))];
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        if (str_contains($query->sql, 'from "signals"')) {
            $asked[] = array_values(array_filter($query->bindings, is_int(...)));
        }
    });

    expect(lwCall(new CurrentlyLoggedIn, 'signalSummary', $nobody))->toBe([])->and($asked)->toBe([]);

    lwCall(new CurrentlyLoggedIn, 'signalSummary', $sessions);

    expect($asked)->toBe([[$noor->id]]);
});

it('queries no events when no session is expanded', function (): void {
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    expect(lwCall(new CurrentlyLoggedIn, 'expandedEvents')->all())->toBe([])->and($sql)->toBe([]);
});

it('shows no events for a session that is gone or has no account', function (bool $exists): void {
    $component = new CurrentlyLoggedIn;
    $component->expanded = $exists ? lwSession(lwInstall(), null)->id : 999999;

    expect(lwCall($component, 'expandedEvents')->all())->toBe([]);
})->with(['no account' => [true], 'gone' => [false]]);

it('shows the newest fifty events from a minute before the login', function (): void {
    $install = lwInstall();
    $site = lwSite($install);
    $account = lwAccount($install, null);
    $session = lwSession($install, $account, ['login_at' => now()->subHours(3), 'first_seen_at' => now()->subHour()]);
    $row = ['account_id' => $account->id, 'wp_user_id' => $account->wp_user_id];
    lwEvents($site, [$row + ['occurred_at' => now()->subHours(2), 'object_label' => 'before first seen']]);
    $component = new CurrentlyLoggedIn;
    $component->expanded = $session->id;

    expect(lwCall($component, 'expandedEvents')->pluck('object_label')->all())->toBe(['before first seen']);

    $login = now()->subHours(3);
    lwEvents($site, [
        $row + ['occurred_at' => $login->copy()->subSeconds(30), 'object_label' => 'half a minute before'],
        $row + ['occurred_at' => $login->copy()->subSeconds(90), 'object_label' => 'too early'],
    ]);

    expect(lwCall($component, 'expandedEvents')->pluck('object_label')->all())->toBe(['before first seen', 'half a minute before']);

    lwEvents($site, array_fill(0, 49, $row + ['occurred_at' => now()->subMinutes(5), 'object_label' => 'recent']));
    $shown = lwCall($component, 'expandedEvents')->pluck('object_label');

    expect($shown)->toHaveCount(50)
        ->and($shown->last())->toBe('before first seen');
});

it("draws a quarter-hour point from a day ago to now, summing each install's highest sample", function (): void {
    lwOperator();
    $one = lwInstall('One');
    $two = lwInstall('Two');
    $start = now()->subDay()->startOfHour();
    $sample = fn (Install $install, Carbon $at, int $active) => ActivitySample::create([
        'install_id' => $install->id, 'sampled_at' => $at, 'open_sessions' => $active, 'active_5m' => $active,
    ]);
    $sample($one, $start->copy()->addMinutes(16), 3);
    $sample($one, $start->copy()->addMinutes(20), 5);
    $sample($two, $start->copy()->addMinutes(17), 2);
    $sample($two, now(), 4);

    $line = new ActiveNow()->sparkline();
    $first = intdiv($start->getTimestamp(), 900);
    $count = intdiv(now()->getTimestamp(), 900) - $first + 1;
    $values = array_column($line['points'], 'value');

    expect($line['points'])->toHaveCount($count)
        ->and($line['points'][0]['at']->getTimestamp())->toBe($first * 900)
        ->and($line['points'][1]['at']->getTimestamp())->toBe(($first + 1) * 900)
        ->and($values)->toBe(array_replace(array_fill(0, $count, 0), [1 => 7, $count - 1 => 4]))
        ->and($line['max'])->toBe(7);

    session([Scope::SESSION_KEY => 'install:'.$two->id]);

    expect(new ActiveNow()->sparkline()['max'])->toBe(4);
});

it('puts the sparkline peak at one when nobody was active', function (): void {
    expect(new ActiveNow()->sparkline()['max'])->toBe(1);
});

// ---- alerts and multiple IPs ----

it('pages alerts by fifty and loads who they are about with them', function (): void {
    $user = lwOperator();
    foreach (['Noor Hale', 'Tunde Okafor'] as $i => $name) {
        lwSignal(lwPerson($name), ['install_id' => lwInstall("Install {$i}")->id, 'acknowledged_at' => now(), 'acknowledged_by' => $i === 0 ? $user->id : User::factory()->create()->id]);
    }

    $signals = Livewire::test(Alerts::class)->set('show', 'acknowledged')->instance()->render()->getData()['signals'];

    expect($signals->perPage())->toBe(50)
        ->and($signals->total())->toBe(2)
        ->and(lwNotLoaded($signals, ['identity', 'install', 'acknowledger']))->toBe([]);
});

it('lists people with concurrent signals by score, both kinds, within the site picker', function (): void {
    lwOperator();
    $one = lwInstall('One');
    $two = lwInstall('Two');
    $noor = lwPerson('Noor Hale');
    $tunde = lwPerson('Tunde Okafor');
    lwAccount($one, $noor);
    lwAccount($two, $tunde);
    lwSignal($noor, ['weight' => 3, 'last_seen_at' => now()->subMinutes(1), 'install_id' => $one->id]);
    lwSignal($tunde, ['weight' => 8, 'kind' => 'concurrent_agents', 'last_seen_at' => now()->subHours(2), 'install_id' => $two->id]);

    $lazy = lwLazy(fn () => Livewire::test(MultipleIps::class)->assertViewHas('people', fn ($people): bool => $people->keys()->all() === [$tunde->id, $noor->id]));
    expect($lazy)->not->toContain('Signal.identity');

    session([Scope::SESSION_KEY => 'install:'.$one->id]);

    Livewire::test(MultipleIps::class)->assertViewHas('people', fn ($people): bool => $people->keys()->all() === [$noor->id]);
});

// ---- activity feed ----

function lwFeed(array $filters): array
{
    $component = Livewire::test(ActivityFeed::class);
    foreach ($filters as $name => $value) {
        $component->set($name, $value);
    }

    return $component->viewData('events')->pluck('object_label')->sort()->values()->all();
}

it('goes back to the first page when a filter changes or is cleared', function (): void {
    lwOperator();

    lwOnPage(Livewire::test(ActivityFeed::class))->set('search', 'x')->assertSet('paginators.page', 1);

    $component = Livewire::test(ActivityFeed::class)
        ->set('person', 'a')->set('class', 'content')->set('ipClass', 'uams')->set('event', 'login.success')
        ->set('from', '2026-09-01')->set('to', '2026-09-02')->set('search', 'b');

    lwOnPage($component)->call('clearFilters')->assertSet('paginators.page', 1)
        ->assertSet('person', '')->assertSet('class', '')->assertSet('ipClass', '')->assertSet('event', '')
        ->assertSet('from', '')->assertSet('to', '')->assertSet('search', '');
});

it('filters by the person typed, anywhere in the login or name, ignoring spaces around it', function (): void {
    lwOperator();
    $site = lwSite(lwInstall());
    lwEvents($site, [['user_login' => 'rmarlowe', 'object_label' => 'one'], ['user_login' => 'jvance', 'object_label' => 'another'], ['object_label' => 'nobody']]);

    expect(lwFeed(['person' => '  marl  ']))->toBe(['one'])
        ->and(lwFeed(['person' => '   ']))->toBe(['another', 'nobody', 'one']);
});

it('filters by class, address class, and what the object is called', function (): void {
    lwOperator();
    $site = lwSite(lwInstall());
    lwEvents($site, [
        ['event_class' => 'content', 'ip_class' => 'uams', 'object_label' => 'Pharmacy Hours Notice'],
        ['event_class' => 'identity', 'ip_class' => 'tor', 'object_label' => 'Parking Map'],
        // No label, so even a pattern that matches any label leaves it out.
        [],
    ]);

    expect(lwFeed(['class' => 'content']))->toBe(['Pharmacy Hours Notice'])
        ->and(lwFeed(['ipClass' => 'tor']))->toBe(['Parking Map'])
        ->and(lwFeed(['search' => '  Hours  ']))->toBe(['Pharmacy Hours Notice'])
        ->and(lwFeed(['search' => '   ']))->toHaveCount(3);
});

it('treats a backslash, a percent sign, and an underscore as themselves', function (string $typed, string $label): void {
    lwOperator();
    $site = lwSite(lwInstall());
    lwEvents($site, [['object_label' => 'back\\slash'], ['object_label' => 'per%cent'], ['object_label' => 'under_score'], ['object_label' => 'plain']]);

    expect(lwFeed(['search' => $typed]))->toBe([$label]);
})->with([['\\', 'back\\slash'], ['%', 'per%cent'], ['_', 'under_score']]);

it('takes whole Central days between the two dates', function (): void {
    lwOperator();
    $site = lwSite(lwInstall());
    $at = fn (string $central): Carbon => Carbon::parse($central, 'America/Chicago')->utc();
    lwEvents($site, [
        ['occurred_at' => $at('2026-09-09 23:30'), 'object_label' => 'ninth'],
        ['occurred_at' => $at('2026-09-10 00:30'), 'object_label' => 'early tenth'],
        ['occurred_at' => $at('2026-09-10 23:30'), 'object_label' => 'late tenth'],
        ['occurred_at' => $at('2026-09-11 00:30'), 'object_label' => 'eleventh'],
    ]);

    expect(lwFeed(['from' => '2026-09-10', 'to' => '2026-09-10']))->toBe(['early tenth', 'late tenth']);
});

it('takes a class list configured as text', function (string $component, string $setting, string $property): void {
    lwOperator();
    config(["rollcall.{$setting}" => 'content']);
    $page = new $component;
    if ($page instanceof PersonPage) {
        $page->identity = lwPerson('Noor Hale');
    }

    $page->{$property} = 'content';

    expect($page->render())->toBeInstanceOf(View::class);
})->with([
    [ActivityFeed::class, 'event_classes', 'class'],
    [ActivityFeed::class, 'ip_classes', 'ipClass'],
    [PersonPage::class, 'event_classes', 'class'],
]);

it('pages the feed by fifty and loads what each row shows with it', function (): void {
    lwOperator();
    foreach (['Noor Hale', 'Tunde Okafor'] as $i => $name) {
        $install = lwInstall("Install {$i}");
        $account = lwAccount($install, lwPerson($name));
        lwEvents(lwSite($install), [['account_id' => $account->id]]);
    }

    $lazy = lwLazy(fn () => Livewire::test(ActivityFeed::class)->assertViewHas('events', fn ($events): bool => $events->perPage() === 50 && $events->total() === 2));

    expect($lazy)->toBe([]);
});

// ---- block list ----

it('adds a block from the form, trimmed, and clears the form', function (): void {
    lwOperator();
    $install = lwInstall();

    Livewire::test(BlocklistPage::class)->set('cidr', '  203.0.113.9  ')->set('days', 30)->set('installId', (string) $install->id)->set('reason', 'Guessing')
        ->call('add')->assertHasNoErrors()
        ->assertSet('cidr', '')->assertSet('reason', '')->assertSet('installId', '')->assertSet('days', 7);
    $block = BlockedAddress::query()->sole();

    expect([$block->cidr, $block->install_id, $block->reason])->toBe(['203.0.113.9', $install->id, 'Guessing'])
        ->and($block->expires_at->timestamp)->toBe(now()->addDays(30)->timestamp);
});

it('measures a typed range without the spaces around it', function (): void {
    lwOperator();

    Livewire::test(BlocklistPage::class)->set('cidr', str_repeat(' ', 50).'203.0.113.9')->set('reason', 'Guessing')->call('add')->assertHasNoErrors();

    expect(BlockedAddress::query()->sole()->cidr)->toBe('203.0.113.9');
});

it('refuses a block whose length of time was sent empty', function (): void {
    lwOperator();
    $component = Livewire::test(BlocklistPage::class)->set('cidr', '203.0.113.9')->set('reason', 'Guessing');

    // The browser sends the change and the call together, which leaves the number unset.
    $component->update([['method' => 'add', 'params' => [], 'path' => '']], ['days' => ''])->assertHasErrors(['days' => 'required']);

    expect(BlockedAddress::query()->count())->toBe(0);
});

it('refuses a block it cannot take, naming the rule', function (array $set, string $field, string $rule): void {
    lwOperator();
    $component = Livewire::test(BlocklistPage::class)->set('cidr', '203.0.113.9')->set('reason', 'Guessing');
    foreach ($set as $name => $value) {
        $component->set($name, $value);
    }

    $component->call('add')->assertHasErrors([$field => $rule]);

    expect(BlockedAddress::query()->count())->toBe(0);
})->with([
    'no address' => [['cidr' => '   '], 'cidr', 'required'],
    'a long address' => [['cidr' => str_repeat('1', 50)], 'cidr', 'max'],
    'another length of time' => [['days' => 5], 'days', 'in'],
    'an unknown install' => [['installId' => '999999'], 'installId', 'exists'],
    'an install ID that is text' => [['installId' => 'abc'], 'installId', 'regex'],
    'an install ID the database would read another way' => [['installId' => '1_0'], 'installId', 'regex'],
    'an install ID past a bigint' => [['installId' => str_repeat('9', 19)], 'installId', 'regex'],
    'an install ID with a line break' => [['installId' => "1\n"], 'installId', 'regex'],
    'an install ID of spaces' => [['installId' => '  '], 'installId', 'required'],
    'no reason' => [['reason' => ''], 'reason', 'required'],
    'a long reason' => [['reason' => str_repeat('a', 1001)], 'reason', 'max'],
]);

it('takes a reason of a thousand characters', function (): void {
    lwOperator();

    Livewire::test(BlocklistPage::class)->set('cidr', '203.0.113.9')->set('reason', str_repeat('a', 1000))->call('add')->assertHasNoErrors();
});

it('lists at most five hundred entries, with who and where loaded', function (): void {
    $user = lwOperator();
    $install = lwInstall();
    $add = fn (int $count, ?int $installId) => DB::table('blocked_addresses')->insert(array_fill(0, $count, [
        'cidr' => '203.0.113.9', 'install_id' => $installId, 'reason' => 'x', 'created_by' => $user->id, 'created_at' => now(), 'expires_at' => now()->addDay(),
    ]));
    $add(1, $install->id);
    $add(1, lwInstall('Second')->id);

    expect(lwLazy(fn () => Livewire::test(BlocklistPage::class)))->toBe([]);

    $add(499, null);

    Livewire::test(BlocklistPage::class)->assertViewHas('entries', fn ($entries): bool => $entries->count() === 500);

    expect(lwNotLoaded(new BlocklistPage()->render()->getData()['entries'], ['install', 'creator', 'remover']))->toBe([]);
});

it('says whether each install has the current list', function (): void {
    lwOperator();
    $none = lwInstall('None');
    $current = lwInstall('Current');
    $old = lwInstall('Old');
    app(Blocklist::class)->add('203.0.113.9', 7, 'x', User::factory()->create());
    $current->forceFill(['blocklist_version' => app(Blocklist::class)->forInstall($current)['version']])->save();
    $old->forceFill(['blocklist_version' => str_repeat('0', 64)])->save();

    Livewire::test(BlocklistPage::class)->assertViewHas('sync', fn ($sync): bool => $sync->all() === [
        $current->id => true, $none->id => false, $old->id => false,
    ]);
});

// ---- failed logins ----

it('keeps a period it offers and falls back to a day otherwise', function (string $method): void {
    lwOperator();

    foreach (['7d' => '7d', '30d' => '30d', 'year' => '24h'] as $asked => $kept) {
        $component = Livewire::test(FailedLogins::class);
        $method === 'setPeriod' ? $component->call('setPeriod', $asked) : $component->set('period', $asked);
        $component->assertSet('period', $kept);
    }
})->with(['setPeriod', 'set']);

it('keeps the fallback when the period setter is called without a render', function (): void {
    $component = new FailedLogins;
    $component->setPeriod('year');

    expect($component->period)->toBe('24h');
    $component->setPeriod('30d');
    expect($component->period)->toBe('30d');
});

it('lists the twenty-five busiest usernames and addresses', function (): void {
    $site = lwSite(lwInstall());
    $rows = array_map(fn (int $i): array => lwFailed("name{$i}", "203.0.113.{$i}"), range(1, 26));
    lwEvents($site, [...$rows, lwFailed('name26', '203.0.113.26')]);
    $names = FailedLogins::byUsername(now()->subDay(), new Scope);
    $addresses = FailedLogins::byIp(now()->subDay(), new Scope);

    // The last one in has the most attempts, so it leads both lists.
    expect($names)->toHaveCount(25)
        ->and($names->first()->username)->toBe('name26')
        ->and($addresses)->toHaveCount(25)
        ->and($addresses->first()->ip)->toBe('203.0.113.26');
});

it('draws a point for each hour of a day, in Central time', function (): void {
    lwOperator();
    $site = lwSite(lwInstall());
    lwEvents($site, [lwFailed('a', at: now()->subHours(2)), lwFailed('b', at: now()->subHours(2)), lwFailed('c', at: now())]);

    $line = Livewire::test(FailedLogins::class)->viewData('timeline');

    // Now is 2:20 p.m. Central, so the first hour began at 2 p.m. the day before.
    expect($line['points'])->toHaveCount(25)
        ->and($line['points'][0])->toBe(['label' => '2 pm', 'value' => 0])
        ->and($line['points'][1])->toBe(['label' => '3 pm', 'value' => 0])
        ->and($line['points'][22])->toBe(['label' => '12 pm', 'value' => 2])
        ->and($line['points'][24])->toBe(['label' => '2 pm', 'value' => 1])
        ->and($line['max'])->toBe(2);
});

it('draws a point for each day of a week', function (): void {
    lwOperator();
    $site = lwSite(lwInstall());
    lwEvents($site, [lwFailed('a', at: now()->subDays(2))]);

    $line = Livewire::test(FailedLogins::class)->call('setPeriod', '7d')->viewData('timeline');

    expect(array_column($line['points'], 'label'))->toBe(['Sep 23', 'Sep 24', 'Sep 25', 'Sep 26', 'Sep 27', 'Sep 28', 'Sep 29', 'Sep 30'])
        ->and(array_column($line['points'], 'value'))->toBe([0, 0, 0, 0, 0, 1, 0, 0])
        ->and($line['max'])->toBe(1);
});

it('puts the timeline peak at one with no failures', function (): void {
    lwOperator();

    expect(Livewire::test(FailedLogins::class)->viewData('timeline')['max'])->toBe(1);
});

// ---- known networks ----

it('tells an address range from other text', function (string $value, bool $valid): void {
    expect(KnownNetworks::validCidr($value))->toBe($valid);
})->with([
    ['192.0.2.0/32', true],
    ['192.0.2.0/33', false],
    ['2001:db8::/128', true],
    ['2001:db8::/129', false],
    ['not a range', false],
    ['999.0.2.0/24', false],
]);

it('adds a network, applies it at once, audits it, and clears the form', function (string $notes, ?string $stored): void {
    lwOperator();
    $classifier = app(IpClassifier::class);
    $before = $classifier->classify('192.0.2.5');

    Livewire::test(KnownNetworks::class)->set('cidr', '  192.0.2.0/24  ')->set('label', 'Office')->set('notes', $notes)
        ->call('add')->assertHasNoErrors()->assertSet('cidr', '')->assertSet('label', '')->assertSet('notes', '');
    $network = KnownNetwork::query()->sole();
    $audit = DashboardAudit::query()->where('action', 'network_add')->sole();

    expect($before)->not->toBe('uams')
        ->and(app(IpClassifier::class)->classify('192.0.2.5'))->toBe('uams')
        ->and($network->only(['cidr', 'label', 'ip_class', 'notes']))->toBe(['cidr' => '192.0.2.0/24', 'label' => 'Office', 'ip_class' => 'uams', 'notes' => $stored])
        ->and($audit->target)->toBe('network:'.$network->id)
        ->and($audit->detail)->toEqual(['cidr' => '192.0.2.0/24', 'class' => 'uams']);

    Livewire::test(KnownNetworks::class)->call('remove', $network->id);
    $removed = DashboardAudit::query()->where('action', 'network_remove')->sole();

    expect(app(IpClassifier::class)->classify('192.0.2.5'))->toBe($before)
        ->and($removed->target)->toBe('network:'.$network->id)
        ->and($removed->detail)->toEqual(['cidr' => '192.0.2.0/24', 'class' => 'uams']);
})->with([
    'with notes' => ['Main NAT', 'Main NAT'],
    'without' => ['', null],
]);

it('refuses a network it cannot take, naming the rule', function (string $field, string $value, string $rule): void {
    lwOperator();

    Livewire::test(KnownNetworks::class)->set('cidr', '192.0.2.0/24')->set('label', 'Office')->set($field, $value)
        ->call('add')->assertHasErrors([$field => $rule]);

    expect(KnownNetwork::query()->count())->toBe(0);
})->with([
    ['cidr', '  ', 'required'],
    ['cidr', str_repeat('1', 50), 'max'],
    ['label', '', 'required'],
    ['label', str_repeat('a', 256), 'max'],
    ['ipClass', '', 'required'],
    ['ipClass', 'martian', 'in'],
    ['notes', str_repeat('a', 1001), 'max'],
]);

it('takes a label of 255 characters and notes of a thousand', function (): void {
    lwOperator();

    Livewire::test(KnownNetworks::class)->set('cidr', '192.0.2.0/24')->set('label', str_repeat('a', 255))->set('notes', str_repeat('b', 1000))
        ->call('add')->assertHasNoErrors();
});

// ---- most logins ----

it('counts over seven, thirty or ninety days, and seven when asked anything else', function (int $asked, int $days): void {
    lwOperator();

    $set = new MostLogins;
    $set->setDays($asked);

    expect($set->days)->toBe($days);
    Livewire::test(MostLogins::class)->set('days', $asked)->assertSet('days', $days);
})->with([[7, 7], [30, 30], [90, 90], [6, 7], [8, 7], [29, 7], [31, 7], [89, 7], [91, 7]]);

it('lists the fifty busiest people and sites', function (): void {
    lwOperator();
    $install = lwInstall();
    $rows = [];
    foreach (range(1, 51) as $i) {
        $site = lwSite($install, $i);
        $rows[$i] = [$site, ['account_id' => lwAccount($install, null)->id]];
    }

    foreach ($rows as [$site, $row]) {
        lwEvents($site, [$row]);
    }

    // The last one in logs in twice, so it leads both lists.
    [$busiest, $row] = $rows[51];
    lwEvents($busiest, [$row]);
    $people = MostLogins::byPerson(7, new Scope);
    $sites = Livewire::test(MostLogins::class)->call('setBy', 'site')->viewData('rows');

    expect($people)->toHaveCount(50)
        ->and((int) $people->first()->logins_count)->toBe(2)
        ->and($sites)->toHaveCount(50)
        ->and((int) $sites->first()->logins_count)->toBe(2);
});

it('ranks sites within the site picker', function (): void {
    lwOperator();
    $one = lwInstall('One');
    $two = lwInstall('Two');
    lwEvents(lwSite($one), [[]]);
    lwEvents(lwSite($two), [[]]);
    session([Scope::SESSION_KEY => 'install:'.$two->id]);

    Livewire::test(MostLogins::class)->call('setBy', 'site')->assertViewHas('rows', fn ($rows): bool => $rows->pluck('install')->all() === ['Two']);
});

// ---- the person page ----

it('goes back to the first page of the timeline when the class changes', function (): void {
    lwOperator();

    lwOnPage(Livewire::test(PersonPage::class, ['identity' => lwPerson('Noor Hale')]))->set('class', 'content')->assertSet('paginators.page', 1);
});

it('keeps a note, trimmed, with who wrote it and when', function (): void {
    $user = lwOperator();
    $person = lwPerson('Noor Hale');

    Livewire::test(PersonPage::class, ['identity' => $person])->set('note', '  Called the service desk  ')->call('addNote')
        ->assertHasNoErrors()->assertSet('note', '')->assertSet('message', 'Note added.');
    $note = IdentityNote::query()->sole();

    expect($note->only(['identity_id', 'user_id', 'body']))->toBe(['identity_id' => $person->id, 'user_id' => $user->id, 'body' => 'Called the service desk'])
        ->and($note->created_at->timestamp)->toBe(now()->timestamp);
});

it('refuses an empty or overlong note', function (string $body, string $rule): void {
    lwOperator();

    Livewire::test(PersonPage::class, ['identity' => lwPerson('Noor Hale')])->set('note', $body)->call('addNote')->assertHasErrors(['note' => $rule]);

    expect(IdentityNote::query()->count())->toBe(0);
})->with([['', 'required'], [str_repeat('a', 2001), 'max']]);

it('marks and unmarks Web Services, saying which', function (): void {
    lwOperator();
    $person = lwPerson('Noor Hale');

    $component = Livewire::test(PersonPage::class, ['identity' => $person])->call('toggleWebServices')->assertSet('message', 'Marked as Web Services.');
    $component->call('toggleWebServices')->assertSet('message', 'No longer marked as Web Services.');
    $audits = DashboardAudit::query()->where('action', 'web_services')->orderBy('id')->get();

    expect($audits->pluck('target')->unique()->all())->toBe(['identity:'.$person->id])
        ->and($audits->pluck('detail')->all())->toEqual([['is_web_services' => true], ['is_web_services' => false]]);
});

it('clears the search after a merge and says who was merged', function (): void {
    lwOperator();
    $into = lwPerson('Noor Hale');
    $from = lwPerson('N. Hale');

    Livewire::test(PersonPage::class, ['identity' => $into])->set('mergeSearch', 'Hale')->call('merge', $from->id)
        ->assertSet('mergeSearch', '')->assertSet('message', 'Merged N. Hale into this person.');
});

it("loads a person's accounts, timeline and signals with what each shows", function (): void {
    $user = lwOperator();
    $person = lwPerson('Noor Hale');
    foreach (['One', 'Two'] as $name) {
        $install = lwInstall($name);
        $account = lwAccount($install, $person);
        lwEvents(lwSite($install), [['account_id' => $account->id]]);
        lwSignal($person, ['install_id' => $install->id, 'acknowledged_at' => now(), 'acknowledged_by' => $user->id]);
    }

    $component = null;
    $lazy = lwLazy(function () use (&$component, $person): void {
        $component = Livewire::test(PersonPage::class, ['identity' => $person]);
    });

    expect($lazy)->toBe([])
        ->and($component->viewData('timeline')->perPage())->toBe(50)
        ->and($component->viewData('accounts')->first()->relationLoaded('install'))->toBeTrue();

    $data = Livewire::test(PersonPage::class, ['identity' => $person])->instance()->render()->getData();

    expect(lwNotLoaded($data['accounts'], ['install']))->toBe([])
        ->and(lwNotLoaded($data['timeline'], ['site', 'install', 'account']))->toBe([])
        ->and(lwNotLoaded($data['timeline']->pluck('account'), ['identity']))->toBe([])
        ->and(lwNotLoaded($data['signals'], ['identity', 'install', 'acknowledger']))->toBe([]);
});

it('shows the twenty sessions that ended last', function (): void {
    lwOperator();
    $person = lwPerson('Noor Hale');
    $install = lwInstall();
    $account = lwAccount($install, $person);
    $sessions = [];
    foreach (range(1, 21) as $i) {
        $sessions[$i] = lwSession($install, $account, ['ended_at' => now()->subMinutes($i), 'end_reason' => 'logout'])->id;
    }

    $shown = Livewire::test(PersonPage::class, ['identity' => $person])->viewData('recentSessions')->pluck('id')->all();

    expect($shown)->toBe(array_values(array_slice($sessions, 0, 20)));
});

it('offers other people to merge from two characters, to an operator only', function (): void {
    lwOperator();
    $person = lwPerson('Noor Hale');
    foreach (range(1, 11) as $i) {
        lwPerson("Hale number {$i}");
    }

    $found = fn (string $typed): int => Livewire::test(PersonPage::class, ['identity' => $person])->set('mergeSearch', $typed)->viewData('candidates')->count();

    expect([$found('H'), $found('  H  '), $found('Ha'), $found('Hale number 11')])->toBe([0, 0, 10, 1]);

    $this->actingAs(User::factory()->role('reviewer')->create());

    expect($found('Ha'))->toBe(0);
});

it('ignores spaces around a merge search, and takes its wildcards as text', function (): void {
    lwOperator();
    $person = lwPerson('Noor Hale');
    foreach (['back\\\\slash', 'single\\mark', 'per%%cent', 'under__score', 'plain'] as $name) {
        lwPerson($name);
    }

    $found = fn (string $typed): array => Livewire::test(PersonPage::class, ['identity' => $person])->set('mergeSearch', $typed)->viewData('candidates')->pluck('display_name')->all();

    expect($found('  plain  '))->toBe(['plain'])
        ->and($found('\\\\'))->toBe(['back\\\\slash'])
        ->and($found('%%'))->toBe(['per%%cent'])
        ->and($found('__'))->toBe(['under__score']);
});

// ---- reports ----

it('opens on the last thirty days', function (): void {
    lwOperator();

    Livewire::test(Reports::class)->assertSet('from', '2026-08-31')->assertSet('to', '2026-09-30');
});

it('picks a person and clears the search', function (): void {
    lwOperator();
    $person = lwPerson('Noor Hale');

    Livewire::test(Reports::class)->set('personSearch', 'Noor')->call('pick', $person->id)
        ->assertSet('personSearch', '')->assertSet('identityId', $person->id)
        ->assertViewHas('identity', fn ($identity): bool => $identity->is($person))
        ->call('pick', null)->assertViewHas('identity', null);
});

it('suggests up to eight people from two characters, on the export tab only', function (): void {
    lwOperator();
    foreach (range(1, 9) as $i) {
        lwPerson("Hale number {$i}");
    }

    $matches = fn (string $typed, string $tab = 'export') => Livewire::test(Reports::class)->set('tab', $tab)->set('personSearch', $typed)->instance()->render()->getData()['matches'] ?? null;

    expect($matches('Ha'))->toHaveCount(8)
        ->and($matches('H'))->toBeNull()
        ->and($matches('  H  '))->toBeNull()
        ->and($matches('  number 9  '))->toHaveCount(1)
        ->and($matches('Ha', 'offhours'))->toBeNull();
});

it('takes the wildcards in a person search as text', function (): void {
    lwOperator();
    foreach (['back\\\\slash', 'single\\mark', 'per%%cent', 'under__score', 'plain'] as $name) {
        lwPerson($name);
    }

    $found = fn (string $typed): array => Livewire::test(Reports::class)->set('personSearch', $typed)->viewData('matches')->pluck('display_name')->all();

    expect($found('\\\\'))->toBe(['back\\\\slash'])
        ->and($found('%%'))->toBe(['per%%cent'])
        ->and($found('__'))->toBe(['under__score']);
});

/** The evidence of each off-hours signal the report lists for the given dates. */
function lwOffHours(string $from, string $to): array
{
    return Livewire::test(Reports::class)->set('tab', 'offhours')->set('from', $from)->set('to', $to)
        ->viewData('offHours')->pluck('evidence')->all();
}

function lwOffHour(string $label, Carbon $at, array $attributes = []): void
{
    lwSignal(lwPerson($label), $attributes + ['kind' => 'off_hours', 'evidence' => $label, 'last_seen_at' => $at]);
}

it('lists off-hours logins between whole Central days', function (): void {
    lwOperator();
    $at = fn (string $central): Carbon => Carbon::parse($central, 'America/Chicago')->utc();
    lwOffHour('ninth', $at('2026-09-09 23:30'));
    lwOffHour('early tenth', $at('2026-09-10 00:30'));
    lwOffHour('late tenth', $at('2026-09-10 23:30'));
    lwOffHour('eleventh', $at('2026-09-11 00:30'));
    lwSignal(lwPerson('another kind'), ['last_seen_at' => $at('2026-09-10 12:00')]);

    expect(lwOffHours('2026-09-10', '2026-09-10'))->toBe(['late tenth', 'early tenth']);
});

it('lists the starting midnight of a range, and leaves the ending one to the next day', function (): void {
    lwOperator();
    $at = fn (string $central): Carbon => Carbon::parse($central, 'America/Chicago')->utc();
    lwOffHour('starting midnight', $at('2026-09-10 00:00:00'));
    lwOffHour('last second', $at('2026-09-10 23:59:59'));
    lwOffHour('ending midnight', $at('2026-09-11 00:00:00'));

    expect(lwOffHours('2026-09-10', '2026-09-10'))->toBe(['last second', 'starting midnight']);
});

it('lists a signal last seen this second when no end date is given', function (): void {
    $this->freezeSecond();
    lwOperator();
    lwOffHour('this second', now());

    expect(lwOffHours('', ''))->toBe(['this second']);
});

it('falls back to the last thirty days up to now for dates it cannot read', function (string $unreadable): void {
    lwOperator();
    lwOffHour('older', now()->subDays(30)->subHours(2));
    lwOffHour('inside', now()->subDays(30)->addHours(2));
    lwOffHour('recent', now()->subHour());
    lwOffHour('ahead', now()->addHours(2));

    expect(lwOffHours($unreadable, $unreadable))->toBe(['recent', 'inside']);
})->with(['', 'yesterday', '2026-9-1']);

it('lists at most five hundred, within the site picker, and previews each digest', function (): void {
    lwOperator();
    $one = lwInstall('One');
    $rows = [];
    foreach (range(1, 501) as $i) {
        $rows[] = ['install_id' => null, 'kind' => 'off_hours', 'weight' => 1, 'fingerprint' => "f{$i}", 'evidence' => 'x', 'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subHour()];
    }

    DB::table('signals')->insert($rows);

    expect(lwOffHours('', ''))->toHaveCount(500);

    session([Scope::SESSION_KEY => 'install:'.$one->id]);
    lwOffHour('scoped', now()->subHour(), ['install_id' => $one->id]);

    expect(lwOffHours('', ''))->toBe(['scoped']);
    foreach (['daily', 'weekly'] as $tab) {
        expect(Livewire::test(Reports::class)->set('tab', $tab)->viewData('digestHtml'))->toBeString()->not->toBe('');
    }
});

it('reads a date only in year-month-day form', function (): void {
    $date = fn (string $value): mixed => lwCall(new Reports, 'date', $value, 'America/Chicago');

    expect($date('2026-09-10')?->format('Y-m-d e'))->toBe('2026-09-10 America/Chicago')
        ->and($date('10/09/2026'))->toBeNull()
        ->and($date(''))->toBeNull();
});

// ---- site health and the site page ----

it('shows each install with its sites in blog order and its events counted', function (): void {
    lwOperator();
    $one = lwInstall('One');
    $two = lwInstall('Two');
    lwSite($one, 2, 'Second');
    $site = lwSite($one, 1, 'First');
    lwEvents($site, [['received_at' => now()->subMinutes(10)], ['received_at' => now()->subHours(5)]]);
    lwSite($two);

    $component = Livewire::test(SiteHealth::class);

    expect($component->viewData('installs')->first()->sites->pluck('blog_id')->all())->toBe([1, 2])
        ->and($component->viewData('perHour')->all())->toBe([$one->id => 2])
        ->and($component->viewData('lastHour')->all())->toBe([$one->id => 1]);

    session([Scope::SESSION_KEY => 'install:'.$two->id]);

    Livewire::test(SiteHealth::class)->assertViewHas('installs', fn ($installs): bool => $installs->pluck('name')->all() === ['Two']);

    session()->forget(Scope::SESSION_KEY);

    expect(lwNotLoaded(new SiteHealth()->render()->getData()['installs'], ['sites']))->toBe([]);
});

it('falls back to thirty days on the site page', function (): void {
    lwOperator();
    $page = new SitePage;
    $page->mount(lwSite(lwInstall()));
    $page->days = 5;

    $page->render();

    expect($page->days)->toBe(30);
});

it('limits each section of the site page', function (): void {
    $user = lwOperator();
    $install = lwInstall();
    $site = lwSite($install);
    $events = [];
    foreach (range(1, 11) as $i) {
        $account = lwAccount($install, lwPerson("Person {$i}"));
        $events[] = ['account_id' => $account->id];
        $events[] = lwFailed("name{$i}", "203.0.113.{$i}");
    }

    lwEvents($site, [...$events, ...array_fill(0, 4, ['object_label' => 'more'])]);
    $noor = lwPerson('Noor Hale');
    $account = lwAccount($install, $noor);
    lwSession($install, $account);
    lwSignal($noor, ['kind' => 'concurrent_agents', 'weight' => 4]);
    lwSignal($noor, ['kind' => 'concurrent_ips', 'weight' => 2]);

    $page = Livewire::test(SitePage::class, ['site' => $site]);

    expect($page->viewData('sessions')->perPage())->toBe(25)
        ->and($page->viewData('signals'))->toBe([$noor->id => ['score' => 6, 'labels' => [Signal::LABELS['concurrent_agents'], Signal::LABELS['concurrent_ips']]]])
        ->and($page->viewData('events')->all())->toBe([])
        ->and($page->viewData('topPeople'))->toHaveCount(10)
        ->and($page->viewData('multipleIps')->get($noor->id))->toHaveCount(2)
        ->and($page->viewData('scores'))->toBe([$noor->id => 6])
        ->and($page->viewData('failedByUsername'))->toHaveCount(5)
        ->and($page->viewData('failedByIp'))->toHaveCount(5)
        ->and($page->viewData('recent'))->toHaveCount(25)
        ->and($page->viewData('loginTotals'))->toBe(['logins' => 15, 'people' => 11]);
});

it('loads what the recent activity of a site shows with it', function (): void {
    lwOperator();
    $install = lwInstall();
    $site = lwSite($install);
    foreach (['Noor Hale', 'Tunde Okafor'] as $name) {
        lwEvents($site, [['account_id' => lwAccount($install, lwPerson($name))->id]]);
    }

    $recent = Livewire::test(SitePage::class, ['site' => $site])->viewData('recent');
    $page = new SitePage;
    $page->mount($site);

    expect(lwLazy(function () use ($page): void {
        foreach ($page->render()->getData()['recent'] as $event) {
            $event->site->label();
            $event->install->name;
            $event->account->identity->label();
        }
    }))->toBe([])->and($recent)->toHaveCount(2);
});
