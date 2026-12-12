<?php

use App\Models\Account;
use App\Models\Batch;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Install;
use App\Models\Session;
use App\Models\Signal;
use App\Services\SignalEngine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

const LITTLE_ROCK = ['geo_city' => 'Little Rock', 'geo_region' => 'AR', 'geo_lat' => 34.7465, 'geo_lon' => -92.2896];
const LONDON = ['geo_city' => 'London', 'geo_region' => 'ENG', 'geo_lat' => 51.5072, 'geo_lon' => -0.1276];

beforeEach(function (): void {
    // A Wednesday, noon in Chicago.
    $this->travelTo(Carbon::parse('2026-09-30 17:00:00', 'UTC'));
});

function sigInstall(array $attributes = []): Install
{
    return makeInstall($attributes)[0];
}

/** An account, with a person of its own unless one is given or none is wanted. */
function sigAccount(Install $install, int $user, Identity|bool $identity = true, array $extra = []): Account
{
    if ($identity === true) {
        $identity = Identity::create(['display_name' => "Person $user"]);
    }

    return Account::create($extra + [
        'install_id' => $install->id, 'wp_user_id' => $user, 'identity_id' => $identity === false ? null : $identity->id,
        'user_login' => "user$user", 'first_seen_at' => now(),
    ]);
}

function sigEvent(Install|Account $of, string $event, ?Carbon $at = null, array $extra = []): Event
{
    $account = $of instanceof Account ? $of : null;
    $install = $account instanceof Account ? $account->install : $of;
    // One batch per arrival time: the batch's arrival decides whether an event counts as history.
    $arrived = Carbon::parse($extra['batch_received_at'] ?? $extra['received_at'] ?? now());
    unset($extra['batch_received_at']);
    $batch = Batch::query()->where('install_id', $install->id)->where('received_at', $arrived)->first() ?? Batch::create([
        'install_id' => $install->id, 'stream' => 'events', 'sequence' => Batch::query()->where('install_id', $install->id)->count() + 1,
        'body_hash' => hash('sha256', $install->public_id.$arrived->format('Y-m-d H:i:s.u')),
        'signature' => str_repeat('c', 64), 'item_count' => 0, 'received_at' => $arrived, 'status' => 'processed',
    ]);
    $at ??= now()->subMinutes(5);

    return Event::create(array_replace([
        'event_uuid' => (string) Str::uuid(), 'install_id' => $install->id, 'site_id' => $install->site(1)->id,
        'batch_id' => $batch->id,
        'account_id' => $account?->id, 'event' => $event, 'event_class' => Event::classFor($event),
        'occurred_at' => $at, 'received_at' => now(), 'user_login' => $account?->user_login,
        'ip_hash' => str_repeat('a', 64), 'ip_class' => 'residential',
    ], $extra));
}

function sigLogin(Account $account, ?Carbon $at = null, array $extra = []): Event
{
    return sigEvent($account, 'login.success', $at, $extra);
}

/** A login from long enough ago that this run does not check it. */
function sigOld(Account $account, Carbon $at, array $extra = []): Event
{
    // Received at its own time as an agent that is keeping up delivers it, or a day ago for a login
    // within the last day, so the run never checks it.
    return sigLogin($account, $at, $extra + ['received_at' => $at->copy()->min(now()->subDay())]);
}

/** Run the engine and return what one rule raised, with the run's own count. */
function sigRun(string $kind, ?Carbon $now = null, ?Carbon $backfill = null): array
{
    $result = (new SignalEngine)->run($now, $backfill);

    return [Signal::query()->where('kind', $kind)->orderBy('id')->get()->all(), $result['touched'], $result['created']];
}

/** What the signals of one kind say, without the others that ran beside them. */
function sigRaised(string $kind): array
{
    (new SignalEngine)->run();

    return Signal::query()->where('kind', $kind)->orderBy('id')->get()->all();
}

function sigPrivate(string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(SignalEngine::class, $method)->invoke(new SignalEngine, ...$arguments);
}

function sigSession(Account $account, array $extra = []): Session
{
    return Session::create(array_replace([
        'install_id' => $account->install_id, 'account_id' => $account->id, 'token_hash' => hash('sha256', Str::random(20)),
        'login_at' => now()->subHours(2), 'first_seen_at' => now()->subHours(2), 'last_census_at' => now(),
        'ip_hash' => str_repeat('a', 64), 'ip_class' => 'uams', 'ua_family' => 'Chrome', 'ua_os' => 'Windows',
    ], $extra));
}

// ---- The run itself ----

it('checks what arrived in the half hour before the moment it is given', function (int $seconds, int $raised): void {
    $then = now()->subHours(3);
    sigLogin(sigAccount(sigInstall(), 1), $then->copy()->subHour(), ['received_at' => $then->copy()->subSeconds($seconds), 'occurred_at' => Carbon::parse('2026-09-30 07:00', 'UTC')]);

    [$signals, $touched, $created] = sigRun('off_hours', $then);

    expect($signals)->toHaveCount($raised)->and($touched)->toBe($raised)->and($created)->toHaveCount($raised);
})->with(['thirty minutes' => [1800, 1], 'a second more' => [1801, 0]]);

it('checks by when things happened in a backfill', function (): void {
    $account = sigAccount(sigInstall(), 1);
    sigOld($account, Carbon::parse('2026-09-27 07:00', 'UTC'));

    expect(sigRun('off_hours')[1])->toBe(0)
        ->and(sigRun('off_hours', null, now()->subDays(5))[1])->toBe(1);
});

// ---- Concurrent sessions ----

it('describes sessions open at once from different addresses and browsers', function (): void {
    $install = sigInstall();
    $rae = Identity::create(['display_name' => 'Rae']);
    $one = sigSession(sigAccount($install, 1, $rae), ['ip_class' => 'uams', 'geo_city' => 'Little Rock', 'geo_region' => 'AR']);
    $two = sigSession(sigAccount($install, 2, $rae), [
        'login_at' => null, 'first_seen_at' => now()->subHour(), 'ip_hash' => str_repeat('b', 64), 'ip_class' => 'unknown',
        'geo_city' => 'Conway', 'ua_family' => ' Firefox', 'ua_os' => 'macOS ',
    ]);
    $three = sigSession(sigAccount($install, 3, $rae), [
        'login_at' => now()->subHours(3), 'ip_hash' => null, 'ip_class' => 'va', 'ua_family' => null, 'ua_os' => 'Linux',
    ]);
    $ids = [$one->id, $two->id, $three->id];
    $print = 'i'.$rae->id.':'.sha1(implode(',', $ids));

    [, $touched] = sigRun('concurrent_ips');
    $ips = Signal::query()->where('kind', 'concurrent_ips')->sole();
    $agents = Signal::query()->where('kind', 'concurrent_agents')->sole();

    expect($touched)->toBe(2)
        ->and([$ips->weight, $ips->fingerprint, $ips->identity_id, $ips->context])->toBe([6, $print, $rae->id, ['sessions' => $ids]])
        ->and($ips->evidence)->toBe('Sessions open at the same time from unknown, Conway, address bbbbbbbb since Sep 30 11:00 am and va since Sep 30 9:00 am and uams, Little Rock AR, address aaaaaaaa since Sep 30 10:00 am.')
        ->and([$agents->weight, $agents->fingerprint, $agents->context])->toBe([2, $print, ['sessions' => $ids]])
        ->and($agents->evidence)->toBe('Sessions open at the same time in Chrome on Windows and Firefox on macOS and ? on Linux.');
});

it('weighs two addresses of one kind less, past sessions that belong to no person', function (): void {
    $install = sigInstall();
    sigSession(sigAccount($install, 9, false));
    $rae = Identity::create(['display_name' => 'Rae']);
    sigSession(sigAccount($install, 1, $rae));
    sigSession(sigAccount($install, 2, $rae), ['ip_hash' => str_repeat('b', 64)]);

    [$signals, $touched] = sigRun('concurrent_ips');

    expect($signals)->toHaveCount(1)->and($signals[0]->weight)->toBe(3)->and($touched)->toBe(1);
});

it('says nothing of sessions that share an address and a browser, belong to nobody, or are not both open', function (): void {
    $install = sigInstall();
    $rae = Identity::create(['display_name' => 'Rae']);
    $account = sigAccount($install, 1, $rae);
    sigSession($account);
    sigSession($account);
    sigSession($account, ['ip_hash' => str_repeat('b', 64), 'ua_family' => 'Safari', 'ended_at' => now()]);
    sigSession($account, ['ip_hash' => str_repeat('c', 64), 'ua_family' => 'Edge', 'login_at' => now()->subHours(27)]);
    sigSession(sigAccount($install, 2, false));
    sigSession(sigAccount($install, 3, false), ['ip_hash' => str_repeat('b', 64), 'ua_family' => 'Safari']);
    $off = sigInstall(['name' => 'Retired Network', 'url' => 'https://retired.example.org']);
    $off->forceFill(['disabled_at' => now()])->save();
    sigSession(sigAccount($off, 4, $rae), ['ip_hash' => str_repeat('d', 64), 'ua_family' => 'Firefox']);

    expect(sigRun('concurrent_ips')[1])->toBe(0)->and(Signal::query()->count())->toBe(0);
});

// ---- Impossible travel ----

it('describes travel no flight could make', function (): void {
    $account = sigAccount(sigInstall(), 1);
    $a = sigLogin($account, now()->subHours(2), LITTLE_ROCK);
    $b = sigLogin($account, now()->subHour(), LONDON + ['ip_hash' => str_repeat('b', 64), 'ip_class' => 'hosting']);

    [$signals] = sigRun('impossible_travel');

    expect($signals)->toHaveCount(1)
        ->and([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->context])->toBe([8, 'e'.$a->id.':'.$b->id, ['events' => [$a->id, $b->id]]])
        ->and($signals[0]->evidence)->toBe('Logged in from residential, Little Rock AR, address aaaaaaaa at Sep 30 10:00 am, then from hosting, London ENG, address bbbbbbbb at Sep 30 11:00 am: 7,198 km in 1.0 hours, about 7,198 km/h.')
        ->and($signals[0]->last_seen_at->timestamp)->toBe($b->occurred_at->timestamp);
});

it('counts two logins in the same instant as a minute apart', function (): void {
    $account = sigAccount(sigInstall(), 1);
    sigLogin($account, now()->subHour(), LITTLE_ROCK);
    sigLogin($account, now()->subHour(), LONDON);

    expect(sigRaised('impossible_travel')[0]->evidence)->toEndWith(': 7,198 km in 1 minute, about 431,896 km/h.');
});

it('ignores a hundred kilometers or less', function (float $latitude, int $raised): void {
    $account = sigAccount(sigInstall(), 1);
    sigLogin($account, now()->subMinutes(5), ['geo_city' => 'A', 'geo_lat' => 10.0, 'geo_lon' => 10.0]);
    sigLogin($account, now()->subMinutes(5), ['geo_city' => 'B', 'geo_lat' => $latitude, 'geo_lon' => 10.0]);

    expect(sigRaised('impossible_travel'))->toHaveCount($raised);
})->with(['99.5 km' => [10.894825, 0], '100.5 km' => [10.903818, 1]]);

it('allows the fastest speed set, and no faster', function (): void {
    $km = (new SignalEngine)->distanceKm(34.7465, -92.2896, 51.5072, -0.1276);
    config(['rollcall.signals.max_speed_kmh' => $km]);
    $account = sigAccount(sigInstall(), 1);
    sigLogin($account, now()->subHours(2), LITTLE_ROCK);
    sigLogin($account, now()->subHour(), LONDON);

    expect(sigRaised('impossible_travel'))->toBe([]);
});

it('goes on to the next pair after a short or a slow one', function (): void {
    $install = sigInstall();
    $near = sigAccount($install, 1);
    sigLogin($near, now()->subHours(3), LITTLE_ROCK);
    sigLogin($near, now()->subHours(2), LITTLE_ROCK);
    sigLogin($near, now()->subHour(), LONDON);
    $slow = sigAccount($install, 2);
    sigOld($slow, now()->subHours(30), LITTLE_ROCK);
    sigLogin($slow, now()->subHours(2), LONDON);
    sigLogin($slow, now()->subHour(), LITTLE_ROCK);

    [$signals] = sigRun('impossible_travel');

    expect($signals)->toHaveCount(2);
});

it('places a login only with a city and both coordinates', function (array $place): void {
    $account = sigAccount(sigInstall(), 1);
    sigLogin($account, now()->subMinutes(10), $place);
    sigLogin($account, now()->subMinutes(5), LONDON);

    expect(sigRaised('impossible_travel'))->toBe([]);
})->with([
    'no city' => [['geo_city' => null, 'geo_lat' => -30.0, 'geo_lon' => 100.0]],
    'no latitude' => [['geo_city' => 'Nowhere', 'geo_lat' => null, 'geo_lon' => 100.0]],
    'no longitude' => [['geo_city' => 'Nowhere', 'geo_lat' => 34.7, 'geo_lon' => null]],
]);

it('looks past a login it cannot place to the one before', function (array $place, bool $old): void {
    $account = sigAccount(sigInstall(), 1);
    $first = sigOld($account, now()->subHours(2), LITTLE_ROCK);
    // Between the two, either from long ago or in this run.
    $old ? sigOld($account, now()->subHours(1), $place) : sigLogin($account, now()->subMinutes(10), $place);
    $last = sigLogin($account, now()->subMinutes(5), LONDON);
    config(['rollcall.signals.max_speed_kmh' => 100]);

    expect(array_map(fn (Signal $s): string => $s->fingerprint, sigRaised('impossible_travel')))->toBe(['e'.$first->id.':'.$last->id]);
})->with([
    'no latitude, long ago' => [['geo_city' => 'Nowhere', 'geo_lat' => null, 'geo_lon' => 100.0], true],
    'no longitude, long ago' => [['geo_city' => 'Nowhere', 'geo_lat' => 34.7, 'geo_lon' => null], true],
    'no longitude, in this run' => [['geo_city' => 'Nowhere', 'geo_lat' => 34.7, 'geo_lon' => null], false],
]);

it('counts each pair it raises', function (): void {
    $account = sigAccount(sigInstall(), 1);
    sigLogin($account, now()->subHours(3), LITTLE_ROCK);
    sigLogin($account, now()->subHours(2), LONDON);
    sigLogin($account, now()->subHour(), LITTLE_ROCK);

    [$signals, $touched, $created] = sigRun('impossible_travel');

    expect($signals)->toHaveCount(2)->and($touched)->toBe(count($created));
});

it('measures great-circle distance', function (): void {
    $engine = new SignalEngine;

    expect(round($engine->distanceKm(34.7465, -92.2896, 51.5072, -0.1276), 3))->toBe(7198.272)
        ->and(round($engine->distanceKm(10.0, 20.0, -30.0, 95.0), 3))->toBe(9151.803)
        ->and(round($engine->distanceKm(0.0, 0.0, 0.0, 180.0), 3))->toBe(20015.087);
});

it('writes a duration in minutes under an hour and in hours from one', function (float $hours, string $text): void {
    expect(sigPrivate('duration', $hours))->toBe($text);
})->with([
    [0.001, '1 minute'], [0.5, '30 minutes'], [30.4 / 60, '30 minutes'], [30.6 / 60, '31 minutes'], [59 / 60, '59 minutes'],
    [1.0, '1.0 hours'], [2.26, '2.3 hours'],
]);

// ---- New network ----

it('describes a first login from a new kind of network', function (): void {
    $account = sigAccount(sigInstall(), 1);
    sigOld($account, now()->subDays(3));
    $first = sigLogin($account, now()->subHour(), ['ip_class' => 'residential']);
    $new = sigLogin($account, now()->subMinutes(30), ['ip_class' => 'hosting', 'geo_city' => 'London']);

    [$signals, $touched, $created] = sigRun('new_network');

    expect($signals)->toHaveCount(1)->and($touched)->toBe(count($created))
        ->and([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->install_id, $signals[0]->context])->toBe([2, 'e'.$new->id, $account->install_id, ['events' => [$new->id]]])
        ->and($signals[0]->evidence)->toBe('First login ever from a hosting network: hosting, London, address aaaaaaaa at Sep 30 11:30 am.');
});

it("says nothing of a first login ever, an unknown network, or nobody's login", function (): void {
    $install = sigInstall();
    sigLogin(sigAccount($install, 1), now()->subHour(), ['ip_class' => 'hosting']);
    $account = sigAccount($install, 2);
    sigOld($account, now()->subDays(3));
    sigLogin($account, now()->subHour(), ['ip_class' => 'unknown']);
    sigLogin(sigAccount($install, 3, false), now()->subHour(), ['ip_class' => 'hosting']);

    expect(sigRaised('new_network'))->toBe([]);

    $later = sigAccount($install, 4);
    sigOld($later, now()->subDays(3));
    $new = sigLogin($later, now()->subMinutes(10), ['ip_class' => 'hosting']);

    expect(array_map(fn (Signal $s): string => $s->fingerprint, sigRaised('new_network')))->toBe(['e'.$new->id]);
});

// ---- Off hours ----

it('flags a login outside the working day, and overnight ones as such', function (string $central, ?string $evidence): void {
    $at = Carbon::parse($central, 'America/Chicago')->utc();
    $account = sigAccount(sigInstall(), 1);
    $login = sigLogin($account, $at, ['received_at' => now()]);

    [$signals, $touched, $created] = sigRun('off_hours');

    expect(array_map(fn (Signal $s): string => $s->evidence, $signals))->toBe($evidence === null ? [] : [$evidence])
        ->and($touched)->toBe(count($created));

    if ($evidence !== null) {
        expect([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->context])->toBe([1, 'e'.$login->id, ['events' => [$login->id]]]);
    }
})->with([
    'midnight' => ['2026-09-30 00:00', 'Login at Wed 12:00 am Central (overnight) from residential, address aaaaaaaa.'],
    '4:59' => ['2026-09-30 04:59', 'Login at Wed 4:59 am Central (overnight) from residential, address aaaaaaaa.'],
    '5:00' => ['2026-09-30 05:00', 'Login at Wed 5:00 am Central from residential, address aaaaaaaa.'],
    '5:59' => ['2026-09-30 05:59', 'Login at Wed 5:59 am Central from residential, address aaaaaaaa.'],
    '6:00' => ['2026-09-30 06:00', null],
    '7:59 pm' => ['2026-09-29 19:59', null],
    '8:00 pm' => ['2026-09-29 20:00', 'Login at Tue 8:00 pm Central from residential, address aaaaaaaa.'],
    'a Sunday morning' => ['2026-09-27 10:00', 'Login at Sun 10:00 am Central from residential, address aaaaaaaa.'],
]);

it('goes on past a login in working hours, and past one with nobody', function (): void {
    $install = sigInstall();
    sigLogin(sigAccount($install, 1, false), Carbon::parse('2026-09-30 07:00', 'UTC'));
    $account = sigAccount($install, 2);
    sigLogin($account, Carbon::parse('2026-09-29 15:00', 'UTC'));
    sigLogin($account, Carbon::parse('2026-09-30 07:00', 'UTC'));

    expect(sigRaised('off_hours'))->toHaveCount(1);
});

it("learns a person's usual hours, but never excuses the night", function (): void {
    $account = sigAccount(sigInstall(), 1);
    foreach ([27, 28, 29] as $days) {
        // Weekdays at 9 p.m. and at 1 a.m. Central.
        sigOld($account, Carbon::parse('2026-09-30 02:00', 'UTC')->subDays($days));
        sigOld($account, Carbon::parse('2026-09-30 06:00', 'UTC')->subDays($days));
    }

    sigLogin($account, Carbon::parse('2026-09-30 02:00', 'UTC'));
    $night = sigLogin($account, Carbon::parse('2026-09-30 06:00', 'UTC'));

    expect(array_map(fn (Signal $s): string => $s->fingerprint, sigRaised('off_hours')))->toBe(['e'.$night->id]);
});

/**
 * Whether 9 p.m. on Tuesday, September 29, is a usual hour for a person with these earlier logins.
 *
 * @param  list<string>  $history  Central times
 */
function usualHour(array $history): bool
{
    $account = sigAccount(sigInstall(), 1);
    foreach ($history as $central) {
        sigOld($account, Carbon::parse($central, 'America/Chicago')->utc());
    }

    $at = Carbon::parse('2026-09-29 21:00', 'America/Chicago');
    $login = sigLogin($account, $at->copy()->utc());

    return sigPrivate('hourIsNormalFor', $account->identity_id, $login, $at);
}

it('needs three weeks of history with three logins near the hour on that kind of day', function (array $history, bool $usual): void {
    expect(usualHour($history))->toBe($usual);
})->with([
    'none' => [[], false],
    'three, the first three weeks ago' => [['2026-09-08 21:00', '2026-09-09 21:00', '2026-09-10 21:00'], true],
    'all newer than three weeks' => [['2026-09-09 21:00', '2026-09-10 21:00', '2026-09-11 21:00'], false],
    'two near the hour' => [['2026-09-01 21:00', '2026-09-02 21:00', '2026-09-03 12:00'], false],
    'an hour either side' => [['2026-09-01 20:00', '2026-09-02 22:00', '2026-09-03 21:00'], true],
    'two hours earlier' => [['2026-09-01 19:00', '2026-09-02 19:00', '2026-09-03 19:00'], false],
    'two hours later' => [['2026-09-01 23:00', '2026-09-02 23:00', '2026-09-03 23:00'], false],
    'weekends for a weekday' => [['2026-09-05 21:00', '2026-09-06 21:00', '2026-09-12 21:00'], false],
]);

it('needs a tenth of the history near the hour', function (int $others, bool $usual): void {
    $history = ['2026-09-01 21:00', '2026-09-02 21:00', '2026-09-03 21:00'];
    foreach (range(1, $others) as $n) {
        $history[] = Carbon::parse('2026-08-01 12:00')->addHours($n * 24)->format('Y-m-d H:i');
    }

    expect(usualHour($history))->toBe($usual);
})->with(['3 of 30' => [27, true], '3 of 31' => [28, false]]);

// ---- Dormant account ----

it('flags the first login after 120 days', function (int $days, int $raised): void {
    $account = sigAccount(sigInstall(), 1);
    sigOld($account, now()->subHour()->subDays($days));
    $back = sigLogin($account, now()->subHour());

    [$signals, $touched, $created] = sigRun('dormant_reactivated');

    expect($signals)->toHaveCount($raised)->and($touched)->toBe(count($created));

    if ($raised === 1) {
        expect([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->context])->toBe([3, 'e'.$back->id, ['events' => [$back->id]]])
            ->and($signals[0]->evidence)->toBe('First login in 120 days, at Sep 30 11:00 am from residential, address aaaaaaaa.');
    }
})->with([[119, 0], [120, 1]]);

it('goes on past a first login ever and a recent one to a dormant one', function (): void {
    $install = sigInstall();
    sigLogin(sigAccount($install, 1), now()->subMinutes(25));
    $recent = sigAccount($install, 2);
    sigOld($recent, now()->subDays(2));
    sigLogin($recent, now()->subMinutes(20));
    $dormant = sigAccount($install, 3);
    sigOld($dormant, now()->subDays(200));
    sigLogin($dormant, now()->subMinutes(10));
    sigLogin(sigAccount($install, 4, false), now()->subMinutes(28));

    expect(sigRaised('dormant_reactivated'))->toHaveCount(1);
});

// ---- Failures then success ----

function sigFailure(Install $install, Carbon $at, string $username = 'user1', array $extra = []): Event
{
    return sigEvent($install, 'login.failed', $at, $extra + ['meta' => ['username' => $username]]);
}

it('flags three failures in fifteen minutes then a success from a new address', function (): void {
    $install = sigInstall();
    $account = sigAccount($install, 1);
    $success = now()->subMinutes(5);
    foreach ([900, 300, 1] as $seconds) {
        sigFailure($install, $success->copy()->subSeconds($seconds));
    }

    $login = sigLogin($account, $success);

    [$signals, $touched, $created] = sigRun('fail_then_success');

    expect($signals)->toHaveCount(1)
        ->and($touched)->toBe(count($created))
        ->and([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->install_id, $signals[0]->context])->toBe([5, 'e'.$login->id, $install->id, ['events' => [$login->id]]])
        ->and($signals[0]->evidence)->toBe('3 failed logins for user1 in 15 minutes, then a success from a new address: residential, address aaaaaaaa at Sep 30 11:55 am.');
});

it("counts failures typed as the person's email address", function (): void {
    $install = sigInstall();
    $account = sigAccount($install, 1);
    $success = now()->subMinutes(5);
    foreach ([300, 200, 100] as $seconds) {
        sigFailure($install, $success->copy()->subSeconds($seconds), 'u***@example.org', ['user_login' => 'user1']);
    }

    sigLogin($account, $success);

    expect(sigRaised('fail_then_success'))->toHaveCount(1);
});

it('counts neither an older failure nor two alone', function (): void {
    $install = sigInstall();
    $account = sigAccount($install, 1);
    $success = now()->subMinutes(5);
    foreach ([901, 300, 1] as $seconds) {
        sigFailure($install, $success->copy()->subSeconds($seconds));
    }

    sigLogin($account, $success);

    expect(sigRaised('fail_then_success'))->toBe([]);
});

it('takes an address the person signed in from earlier as known, however recently', function (int $seconds): void {
    $install = sigInstall();
    $account = sigAccount($install, 1);
    $success = now()->subMinutes(5);
    sigOld($account, $success->copy()->subSeconds($seconds));
    foreach ([3, 2, 1] as $before) {
        sigFailure($install, $success->copy()->subSeconds($before));
    }

    sigLogin($account, $success);

    expect(sigRaised('fail_then_success'))->toBe([]);
})->with(['a second before' => [1], 'fourteen minutes before' => [840], 'a day before' => [86400]]);

it('knows an address only from the person signing in', function (string $event, int $raised): void {
    $install = sigInstall();
    $account = sigAccount($install, 1);
    $success = now()->subMinutes(5);
    // Five minutes and a day earlier, from the address of the login.
    foreach ([300, 86400] as $seconds) {
        sigEvent($account, $event, $success->copy()->subSeconds($seconds), ['received_at' => now()->subDay()]);
    }

    foreach ([3, 2, 1] as $before) {
        sigFailure($install, $success->copy()->subSeconds($before));
    }

    sigLogin($account, $success);

    expect(sigRaised('fail_then_success'))->toHaveCount($raised);
})->with([
    'an application password use' => ['app_password.used', 0],
    'a failed login' => ['login.failed', 1],
    'a password reset request' => ['password.reset_requested', 1],
    'a rejected cookie' => ['auth.cookie_bad_hash', 1],
    'a role change' => ['user.role_changed', 1],
    'an edit' => ['post.updated', 1],
    'a plugin change' => ['plugin.activated', 1],
    'an integration event' => ['gform.form_saved', 1],
]);

it('skips a success with no person, login, or address, and goes on to the next', function (): void {
    $install = sigInstall();
    $fail = fn (string $name): array => array_map(fn (int $s): Event => sigFailure($install, now()->subMinutes(10)->subSeconds($s), $name), [1, 2, 3]);
    foreach (['user1', 'user2', 'user3', 'user4'] as $name) {
        $fail($name);
    }

    sigLogin(sigAccount($install, 1, false), now()->subMinutes(9));
    sigLogin(sigAccount($install, 2), now()->subMinutes(8), ['user_login' => null]);
    sigLogin(sigAccount($install, 3), now()->subMinutes(7), ['ip_hash' => null]);
    sigLogin(sigAccount($install, 5), now()->subMinutes(10));
    $last = sigLogin(sigAccount($install, 4), now()->subMinutes(6));

    expect(array_map(fn (Signal $s): string => $s->fingerprint, sigRaised('fail_then_success')))->toBe(['e'.$last->id]);
});

// ---- One address, many people ----

it('flags one address used as three people, for each of them', function (): void {
    $install = sigInstall();
    $accounts = array_map(fn (int $n): Account => sigAccount($install, $n), [1, 2, 3]);
    $first = sigOld($accounts[0], now()->subHours(3), ['geo_city' => 'London']);
    $second = sigOld($accounts[1], now()->subHours(2));
    $third = sigLogin($accounts[2], now()->subHour());

    [$signals, $touched, $created] = sigRun('ip_many_accounts');

    expect($signals)->toHaveCount(3)->and($touched)->toBe(count($created));

    foreach ($accounts as $i => $account) {
        expect([$signals[$i]->identity_id, $signals[$i]->weight, $signals[$i]->fingerprint, $signals[$i]->context])->toBe([
            $account->identity_id, 4, 'h'.str_repeat('a', 64).':2026-09-30:i'.$account->identity_id, ['events' => [$first->id, $second->id, $third->id]],
        ])
            ->and($signals[$i]->evidence)->toBe('One address (residential, London, address aaaaaaaa) logged in as 3 people in 24 hours: Person 1, Person 2, Person 3.')
            ->and($signals[$i]->last_seen_at->timestamp)->toBe($third->occurred_at->timestamp);
    }
});

it('leaves out the known office networks', function (string $class): void {
    $install = sigInstall();
    foreach ([1, 2, 3] as $n) {
        sigLogin(sigAccount($install, $n), now()->subHour(), ['ip_class' => $class]);
    }

    expect(sigRaised('ip_many_accounts'))->toBe([]);
})->with(['uams', 'va', 'ach']);

// ---- Application passwords ----

it('flags an application password used from a new address', function (): void {
    $account = sigAccount(sigInstall(), 1);
    $named = sigEvent($account, 'app_password.used', now()->subMinutes(10), ['object_label' => 'Deploy script']);
    sigEvent($account, 'app_password.used', now()->subMinutes(9), ['object_label' => 'Deploy script']);
    $unnamed = sigEvent($account, 'app_password.used', now()->subMinutes(8), ['ip_hash' => str_repeat('b', 64)]);

    [$signals, $touched, $created] = sigRun('app_password_new_ip');

    expect($signals)->toHaveCount(2)->and($touched)->toBe(count($created))
        ->and([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->context])->toBe([4, 'a'.$account->id.':'.str_repeat('a', 64), ['events' => [$named->id]]])
        ->and($signals[0]->evidence)->toBe('Application password "Deploy script" used from a new address: residential, address aaaaaaaa at Sep 30 11:50 am.')
        ->and($signals[1]->evidence)->toStartWith('Application password "unnamed" used from a new address: residential, address bbbbbbbb');
});

it('takes an application password from an address just signed in from as known', function (): void {
    $account = sigAccount(sigInstall(), 1);
    sigLogin($account, now()->subMinutes(10));
    sigEvent($account, 'app_password.used', now()->subMinutes(5));

    expect(sigRaised('app_password_new_ip'))->toBe([]);
});

it('looks at each account and address once, past those it cannot judge', function (): void {
    $install = sigInstall();
    sigEvent(sigAccount($install, 1, false), 'app_password.used', now()->subMinutes(10));
    $known = sigAccount($install, 2);
    sigOld($known, now()->subDay());
    sigEvent($known, 'app_password.used', now()->subMinutes(9));
    sigEvent(sigAccount($install, 3), 'app_password.used', now()->subMinutes(8));
    sigEvent(sigAccount($install, 4), 'app_password.used', now()->subMinutes(7));

    expect(sigRaised('app_password_new_ip'))->toHaveCount(2);
});

dataset('arrival delays', [
    'delivered within a day' => [24, 24, 0],
    'stamped a month back' => [30 * 24, 30 * 24, 1],
    'delivered on time, processed a month later' => [1, 30 * 24, 0],
]);

it('does not take an address as known from a login whose batch reached the hub long after its stated time', function (int $arrivedHours, int $processedHours, int $raised): void {
    $person = Identity::create(['display_name' => 'Rae']);
    $here = sigAccount(sigInstall(), 1, $person);
    $elsewhere = sigAccount(sigInstall(['name' => 'Other Network', 'url' => 'https://other.example.org']), 1, $person);
    $stated = now()->subDays(40);
    sigLogin($elsewhere, $stated, ['ip_hash' => str_repeat('d', 64),
        'batch_received_at' => $stated->copy()->addHours($arrivedHours), 'received_at' => $stated->copy()->addHours($processedHours)]);
    sigEvent($here, 'app_password.used', now()->subMinutes(5), ['ip_hash' => str_repeat('d', 64)]);

    expect(sigRaised('app_password_new_ip'))->toHaveCount($raised);
})->with('arrival delays');

it('does not take a network as known from a login whose batch reached the hub long after its stated time', function (int $arrivedHours, int $processedHours, int $raised): void {
    $person = Identity::create(['display_name' => 'Rae']);
    $here = sigAccount(sigInstall(), 1, $person);
    $elsewhere = sigAccount(sigInstall(['name' => 'Other Network', 'url' => 'https://other.example.org']), 1, $person);
    sigOld($here, now()->subDays(50));
    $stated = now()->subDays(40);
    sigLogin($elsewhere, $stated, ['ip_class' => 'hosting',
        'batch_received_at' => $stated->copy()->addHours($arrivedHours), 'received_at' => $stated->copy()->addHours($processedHours)]);
    sigLogin($here, now()->subMinutes(5), ['ip_class' => 'hosting']);

    expect(collect(sigRaised('new_network'))->where('install_id', $here->install_id)->count())->toBe($raised);
})->with('arrival delays');

it('does not let a backdated login in the same run stand between two real ones for travel', function (): void {
    $person = Identity::create(['display_name' => 'Rae']);
    $here = sigAccount(sigInstall(), 1, $person);
    $elsewhere = sigAccount(sigInstall(['name' => 'Other Network', 'url' => 'https://other.example.org']), 1, $person);
    sigOld($here, now()->subHours(3), LITTLE_ROCK);
    $london = ['geo_city' => 'London', 'geo_lat' => 51.5072, 'geo_lon' => -0.1276];
    $seed = sigLogin($elsewhere, now()->subDays(90), $london + ['received_at' => now()->subMinutes(4)]);
    $real = sigLogin($here, now()->subMinutes(10), $london);

    $signals = sigRaised('impossible_travel');

    expect($signals)->toHaveCount(1)
        ->and($signals[0]->context['events'][1])->toBe($real->id)
        ->and($signals[0]->context['events'])->not->toContain($seed->id);
});

// ---- Address seen before only on other installs ----

/** A person with an account on two installs; the second is the one the address was seen on. */
function sigTwoInstalls(): array
{
    $person = Identity::create(['display_name' => 'Rae']);

    return [
        sigAccount(sigInstall(), 1, $person),
        sigAccount(sigInstall(['name' => 'Other Network', 'url' => 'https://other.example.org']), 1, $person),
        $person,
    ];
}

it('notes a login or application password use from an address seen before only on other installs', function (string $event): void {
    [$here, $elsewhere, $person] = sigTwoInstalls();
    sigOld($elsewhere, now()->subHours(3), ['ip_hash' => str_repeat('d', 64)]);
    $use = sigEvent($here, $event, now()->subMinutes(10), ['ip_hash' => str_repeat('d', 64)]);
    sigEvent($here, $event, now()->subMinutes(5), ['ip_hash' => str_repeat('d', 64)]);

    [$signals, $touched, $created] = sigRun('address_known_elsewhere');

    expect($signals)->toHaveCount(1)->and($touched)->toBe(count($created))
        ->and([$signals[0]->weight, $signals[0]->identity_id, $signals[0]->install_id, $signals[0]->fingerprint, $signals[0]->context])
        ->toBe([2, $person->id, $here->install_id, 'i'.$person->id.':'.$here->install_id.':'.str_repeat('d', 64), ['events' => [$use->id]]])
        ->and($signals[0]->evidence)->toBe('Address seen before on other installs, with no earlier use on record for this one: residential, address dddddddd at Sep 30 11:50 am.');
})->with(['login.success', 'app_password.used']);

it('notes an application password use that another install vouched for, where the new-address alert stays quiet', function (): void {
    [$here, $elsewhere] = sigTwoInstalls();
    sigOld($elsewhere, now()->subHours(3), ['ip_hash' => str_repeat('d', 64)]);
    sigEvent($here, 'app_password.used', now()->subMinutes(10), ['ip_hash' => str_repeat('d', 64)]);

    (new SignalEngine)->run();

    expect(Signal::query()->where('kind', 'app_password_new_ip')->count())->toBe(0)
        ->and(Signal::query()->where('kind', 'address_known_elsewhere')->count())->toBe(1);
});

it('does not note an address seen before on the same install, or never seen at all', function (): void {
    [$here, $elsewhere] = sigTwoInstalls();
    sigOld($elsewhere, now()->subHours(3), ['ip_hash' => str_repeat('d', 64)]);
    sigOld($here, now()->subHours(2), ['ip_hash' => str_repeat('d', 64)]);
    sigLogin($here, now()->subMinutes(10), ['ip_hash' => str_repeat('d', 64)]);
    sigLogin($here, now()->subMinutes(5), ['ip_hash' => str_repeat('e', 64)]);

    expect(sigRaised('address_known_elsewhere'))->toBe([]);
});

it('does not note an address from a shared network', function (string $class): void {
    [$here, $elsewhere] = sigTwoInstalls();
    sigOld($elsewhere, now()->subHours(3), ['ip_hash' => str_repeat('d', 64), 'ip_class' => $class]);
    sigLogin($here, now()->subMinutes(10), ['ip_hash' => str_repeat('d', 64), 'ip_class' => $class]);

    expect(sigRaised('address_known_elsewhere'))->toBe([]);
})->with(['uams', 'va', 'ach']);

it('does not take an address as seen elsewhere from a login whose batch arrived long after its stated time', function (): void {
    [$here, $elsewhere] = sigTwoInstalls();
    $stated = now()->subDays(40);
    sigLogin($elsewhere, $stated, ['ip_hash' => str_repeat('d', 64), 'received_at' => $stated->copy()->addDays(30)]);
    sigLogin($here, now()->subMinutes(10), ['ip_hash' => str_repeat('d', 64)]);

    expect(sigRaised('address_known_elsewhere'))->toBe([]);
});

it('does not note a use by an account linked to no person, and notes each install and address once', function (): void {
    [$here, $elsewhere, $person] = sigTwoInstalls();
    $third = sigAccount(sigInstall(['name' => 'Third Network', 'url' => 'https://third.example.org']), 1, $person);
    sigOld($elsewhere, now()->subHours(3), ['ip_hash' => str_repeat('d', 64)]);
    sigLogin(sigAccount($here->install, 2, false), now()->subMinutes(12), ['ip_hash' => str_repeat('d', 64)]);
    sigLogin($here, now()->subMinutes(10), ['ip_hash' => str_repeat('d', 64)]);
    sigLogin($third, now()->subMinutes(8), ['ip_hash' => str_repeat('d', 64)]);
    sigLogin($here, now()->subMinutes(6), ['ip_hash' => str_repeat('d', 64)]);

    expect(collect(sigRaised('address_known_elsewhere'))->pluck('install_id')->all())->toBe([$here->install_id, $third->install_id]);
});

// ---- Broad administrator ----

it('records who is an administrator widely, and how', function (int $sites, bool $super, ?string $evidence): void {
    $install = sigInstall();
    $roles = $sites === 0 ? null : array_fill_keys(range(1, $sites), ['administrator']);
    $account = sigAccount($install, 1, true, ['roles_by_blog' => $roles, 'is_super_admin' => $super]);

    [$signals, $touched] = sigRun('broad_admin');

    expect(array_map(fn (Signal $s): string => $s->evidence, $signals))->toBe($evidence === null ? [] : [$evidence])
        ->and($touched)->toBe($evidence === null ? 0 : 1);

    if ($evidence !== null) {
        expect([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->context])->toBe([2, 'i'.$account->identity_id, ['admin_sites' => $sites, 'super_admin' => $super]]);
    }
})->with([
    'four sites' => [4, false, null],
    'five sites' => [5, false, 'Administrator on 5 sites.'],
    'super admin of nothing' => [0, true, 'Super admin.'],
    'super admin of one' => [1, true, 'Super admin. Administrator on 1 site.'],
]);

it("adds a person's sites across accounts, and goes on past those who are not", function (): void {
    $install = sigInstall();
    sigAccount($install, 1, true, ['roles_by_blog' => ['1' => ['administrator']]]);
    $rae = Identity::create(['display_name' => 'Rae']);
    sigAccount($install, 2, $rae, ['roles_by_blog' => ['1' => ['administrator'], '2' => ['administrator'], '3' => ['editor']]]);
    sigAccount($install, 3, $rae, ['roles_by_blog' => ['4' => ['administrator'], '5' => ['administrator'], '6' => ['administrator']]]);
    sigAccount($install, 4, $rae, ['roles_by_blog' => ['7' => ['administrator']], 'deleted_in_wp_at' => now()]);

    expect(array_map(fn (Signal $s): string => $s->evidence, sigRaised('broad_admin')))->toBe(['Administrator on 5 sites.']);
});

// ---- Privilege escalation ----

it('flags each way of being made an administrator', function (string $event, array $meta, ?string $made): void {
    $install = sigInstall();
    $account = sigAccount($install, 1);
    $e = sigEvent($account, $event, now()->subHour(), ['meta' => $meta]);

    $signals = sigRaised('privilege_escalation');

    expect(array_map(fn (Signal $s): string => $s->evidence, $signals))
        ->toBe($made === null ? [] : ["user1 was made $made on Example Clinic Network at Sep 30 11:00 am."]);

    if ($made !== null) {
        expect([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->install_id, $signals[0]->context])->toBe([6, 'e'.$e->id, $install->id, ['events' => [$e->id]]]);
    }
})->with([
    'super admin' => ['superadmin.granted', [], 'super admin'],
    'role raised' => ['user.role_changed', ['from' => ['editor'], 'to' => ['administrator']], 'administrator'],
    'role raised, written as text' => ['user.role_changed', ['from' => 'editor', 'to' => 'administrator'], 'administrator'],
    'role raised from nothing said' => ['user.role_changed', ['to' => ['administrator']], 'administrator'],
    'administrator already' => ['user.role_changed', ['from' => ['administrator'], 'to' => ['administrator', 'editor']], null],
    'administrator already, as text' => ['user.role_changed', ['from' => 'administrator', 'to' => 'administrator'], null],
    'lowered' => ['user.role_changed', ['from' => ['administrator'], 'to' => ['editor']], null],
    'added as administrator' => ['user.added_to_site', ['role' => 'administrator'], 'administrator'],
    'added as editor' => ['user.added_to_site', ['role' => 'editor'], null],
]);

it('flags an account created as an administrator', function (?array $roles, bool $raised): void {
    $install = sigInstall();
    sigAccount($install, 9, true, ['user_login' => 'boss']);
    $e = sigEvent(sigAccount($install, 1), 'user.created', now()->subHour(), ['roles' => $roles, 'actor_id' => 9]);

    $signals = sigRaised('privilege_escalation');

    expect(array_map(fn (Signal $s): string => $s->evidence, $signals))
        ->toBe($raised ? ['user1 was created as administrator on Example Clinic Network at Sep 30 11:00 am by boss.'] : []);

    if ($raised) {
        expect([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->install_id, $signals[0]->context])->toBe([6, 'e'.$e->id, $install->id, ['events' => [$e->id]]]);
    }
})->with([
    'an administrator' => [['administrator'], true],
    'an administrator among other roles' => [['editor', 'administrator'], true],
    'an editor' => [['editor'], false],
    'nothing' => [[], false],
    'roles not said' => [null, false],
]);

it('names the site on a network and who did it, past events that raise nothing', function (): void {
    $install = sigInstall();
    $install->forceFill(['is_multisite' => true])->save();
    $install->site(1)->forceFill(['name' => 'Cardiology'])->save();
    sigEvent(sigAccount($install, 1, false), 'superadmin.granted', now()->subHour());
    sigEvent(sigAccount($install, 2), 'user.added_to_site', now()->subHour(), ['meta' => ['role' => 'editor']]);
    sigAccount($install, 9, true, ['user_login' => 'boss']);
    $account = sigAccount($install, 3);
    sigEvent($account, 'superadmin.granted', now()->subHour(), ['actor_id' => 9, 'user_login' => null]);

    [$signals, $touched, $created] = sigRun('privilege_escalation');

    expect(array_map(fn (Signal $s): string => $s->evidence, $signals))
        ->toBe(['An account was made super admin on Example Clinic Network (Cardiology) at Sep 30 11:00 am by boss.'])
        ->and($touched)->toBe(count($created));
});

it('loads the install and site of every change with the changes', function (): void {
    $install = sigInstall();
    $install->forceFill(['is_multisite' => true])->save();
    foreach ([1, 2] as $user) {
        sigEvent(sigAccount($install, $user), 'superadmin.granted', now()->subHour());
    }

    Model::preventLazyLoading();

    try {
        expect(sigRaised('privilege_escalation'))->toHaveCount(2);
    } finally {
        Model::preventLazyLoading(false);
    }
});

// ---- Platform changes ----

it('describes each platform change', function (string $event, array $extra, string $what): void {
    $install = sigInstall();
    $e = sigEvent($install, $event, now()->subHour(), $extra);

    $signals = sigRaised('platform_change');

    expect($signals)->toHaveCount(1)
        ->and($signals[0]->evidence)->toBe("Someone (no WordPress user) $what on Example Clinic Network at Sep 30 11:00 am.")
        ->and([$signals[0]->weight, $signals[0]->fingerprint, $signals[0]->identity_id, $signals[0]->context])->toBe([5, 'e'.$e->id, null, ['events' => [$e->id]]]);
})->with([
    'a file' => ['file.edited', ['object_label' => 'functions.php'], 'edited functions.php'],
    'an unnamed file' => ['file.edited', [], 'edited a file'],
    'a theme' => ['theme.installed', ['object_label' => 'Example Theme'], 'installed the theme Example Theme'],
    'an unnamed theme' => ['theme.installed', [], 'installed the theme'],
    'a plugin' => ['plugin.installed', ['object_label' => 'Example Forms'], 'installed the plugin Example Forms'],
    'an unnamed plugin' => ['plugin.installed', [], 'installed the plugin'],
    'classes' => ['rollcall.classes_changed', ['meta' => ['from' => ['content', 7], 'to' => ['platform', null, 'content']]], 'changed which Roll Call event classes are off, from content to platform, content'],
    'classes as text' => ['rollcall.classes_changed', ['meta' => ['from' => 'content', 'to' => 'platform']], 'changed which Roll Call event classes are off, from content to platform'],
    'classes unsaid' => ['rollcall.classes_changed', ['meta' => []], 'changed which Roll Call event classes are off, from none to none'],
]);

it('names who made a platform change, and goes on past Web Services', function (): void {
    $install = sigInstall();
    $staff = Identity::create(['display_name' => 'Staff', 'is_web_services' => true]);
    sigEvent(sigAccount($install, 1, $staff), 'plugin.installed', now()->subHour(), ['object_label' => 'Theirs']);
    $account = sigAccount($install, 2);
    sigEvent($account, 'plugin.installed', now()->subMinutes(30), ['object_label' => 'Other']);

    [$signals, $touched, $created] = sigRun('platform_change');

    expect(array_map(fn (Signal $s): array => [$s->identity_id, $s->evidence], $signals))
        ->toBe([[$account->identity_id, 'user2 installed the plugin Other on Example Clinic Network at Sep 30 11:30 am.']])
        ->and($touched)->toBe(count($created));
});

// ---- Silent installs ----

it('flags an install that has stopped pinging, with its last error', function (): void {
    $fine = sigInstall();
    $fine->forceFill(['last_ping_at' => now()])->save();
    $silent = sigInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    $silent->forceFill(['last_ping_at' => now()->subHour(), 'last_error' => 'b'.str_repeat('a', 300)])->save();
    $quiet = sigInstall(['name' => 'Example Portal', 'url' => 'https://portal.example.org']);
    $quiet->forceFill(['last_ping_at' => now()->subHour()])->save();

    [$signals, $touched] = sigRun('install_silent');
    // The installs are read in no set order.
    usort($signals, fn (Signal $a, Signal $b): int => $a->install_id <=> $b->install_id);

    expect($touched)->toBe(2)
        ->and(array_map(fn (Signal $s): array => [$s->install_id, $s->weight, $s->fingerprint, $s->context], $signals))->toBe([
            [$silent->id, 5, 'n'.$silent->id.':'.now()->subHour()->getTimestamp(), ['install' => $silent->id]],
            [$quiet->id, 5, 'n'.$quiet->id.':'.now()->subHour()->getTimestamp(), ['install' => $quiet->id]],
        ])
        ->and($signals[0]->evidence)->toBe('Example Library has sent no health ping since Sep 30 11:00 am. Last error: b'.str_repeat('a', 199).'.')
        ->and($signals[1]->evidence)->toBe('Example Portal has sent no health ping since Sep 30 11:00 am.');
});

// ---- Failed-login bursts ----

/** Failures from one address, so many seconds before now, oldest first. */
function sigBurst(Install $install, array $secondsAgo, array $extra = []): array
{
    return array_map(fn (int $s, int $i): Event => sigFailure($install, now()->subSeconds($s), 'name'.($i % 2), $extra + ['ip_hash' => str_repeat('c', 64)]), $secondsAgo, array_keys($secondsAgo));
}

it('describes the whole of a burst', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    $one = sigInstall();
    $two = sigInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    sigBurst($one, [3000], ['geo_city' => 'Elsewhere']);
    $window = sigBurst($two, [1200, 1100], ['geo_city' => 'London', 'geo_region' => 'ENG']);
    $window[] = sigFailure($one, now()->subSeconds(1000), 'name0', ['ip_hash' => str_repeat('c', 64)]);
    // One more within ten minutes of the others: part of the same burst, though not of its first window.
    $window[] = sigFailure($one, now()->subSeconds(900), 'name9', ['ip_hash' => str_repeat('c', 64)]);

    [$signals, $touched] = sigRun('failed_login_burst');

    expect($signals)->toHaveCount(1)->and($touched)->toBe(1)
        ->and([$signals[0]->weight, $signals[0]->install_id, $signals[0]->identity_id])->toBe([5, $two->id, null])
        ->and($signals[0]->fingerprint)->toBe('h'.str_repeat('c', 64).':'.intdiv($window[0]->occurred_at->getTimestamp(), 600))
        ->and($signals[0]->context)->toEqual([
            'first_event' => $window[0]->id, 'installs' => [$two->id, $one->id],
            'started_at' => $window[0]->occurred_at->toIso8601ZuluString(), 'ended_at' => $window[3]->occurred_at->toIso8601ZuluString(),
        ])
        ->and($signals[0]->evidence)->toBe('4 failed logins in 10 minutes from one address (residential, London ENG, address cccccccc), trying 3 usernames, starting Sep 30 11:40 am.')
        ->and($signals[0]->last_seen_at->timestamp)->toBe($window[2]->occurred_at->timestamp);
});

it('needs more than the limit within the window', function (int $limit, array $secondsAgo, int $raised): void {
    config(['rollcall.signals.failed_burst_count' => $limit]);
    sigBurst(sigInstall(), $secondsAgo);

    expect(sigRaised('failed_login_burst'))->toHaveCount($raised);
})->with([
    'exactly the limit' => [3, [30, 20, 10], 0],
    'one more' => [2, [30, 20, 10], 1],
    'one, over a limit of none' => [0, [10], 1],
    'three spread over 22 minutes' => [2, [1330, 670, 10], 0],
    'three exactly ten minutes apart' => [2, [610, 310, 10], 1],
]);

it('counts a long burst once a window, starting again after each', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    $events = sigBurst(sigInstall(), [70, 60, 50, 40, 30, 20, 10]);

    [$signals, $touched] = sigRun('failed_login_burst');

    // Two windows of three, in one ten-minute bucket: one signal, seen when each filled, for all seven.
    expect($signals)->toHaveCount(1)->and($touched)->toBe(2)
        ->and($signals[0]->context['first_event'])->toBe($events[0]->id)
        ->and($signals[0]->evidence)->toStartWith('7 failed logins in 10 minutes from one address (')
        ->and($signals[0]->first_seen_at->timestamp)->toBe($events[2]->occurred_at->timestamp)
        ->and($signals[0]->last_seen_at->timestamp)->toBe($events[5]->occurred_at->timestamp);
});

it('gives every bucket of a long burst the figures of the whole burst', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    $one = sigInstall();
    $two = sigInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    // Twelve failures two minutes apart, the last three on another install: over twice the limit.
    $events = sigBurst($one, range(1340, 380, 120));
    foreach ([260, 140, 20] as $ago) {
        $events[] = sigFailure($two, now()->subSeconds($ago), 'another', ['ip_hash' => str_repeat('c', 64)]);
    }

    [$signals] = sigRun('failed_login_burst');

    $buckets = array_values(array_unique(array_map(fn (int $i): string => 'h'.str_repeat('c', 64).':'.intdiv($events[$i]->occurred_at->getTimestamp(), 600), [0, 3, 6, 9])));
    expect(array_map(fn (Signal $s): string => $s->fingerprint, $signals))->toEqualCanonicalizing($buckets)
        ->and(count($buckets))->toBeGreaterThan(1);

    foreach ($signals as $signal) {
        expect($signal->evidence)->toStartWith('12 failed logins over 22 minutes from one address (')
            ->toContain('trying 3 usernames, starting '.$events[0]->occurred_at->copy()->setTimezone('America/Chicago')->format('M j g:i a').'.')
            ->and($signal->context)->toEqual([
                'first_event' => $events[0]->id, 'installs' => [$one->id, $two->id],
                'started_at' => $events[0]->occurred_at->toIso8601ZuluString(), 'ended_at' => $events[11]->occurred_at->toIso8601ZuluString(),
            ]);
    }

    // Each signal keeps its own window's install and times, not the burst's.
    $seen = [];
    foreach ([[0, 2], [3, 5], [6, 8], [9, 11]] as [$opened, $filled]) {
        $key = 'h'.str_repeat('c', 64).':'.intdiv($events[$opened]->occurred_at->getTimestamp(), 600);
        $seen[$key] ??= [$events[$opened]->install_id, $events[$filled]->occurred_at->timestamp];
        $seen[$key][2] = $events[$filled]->occurred_at->timestamp;
    }

    foreach ($signals as $signal) {
        expect([$signal->install_id, $signal->first_seen_at->timestamp, $signal->last_seen_at->timestamp])->toBe($seen[$signal->fingerprint]);
    }

    expect($signals[count($signals) - 1]->install_id)->not->toBeNull()
        ->and(array_column($seen, 0))->toContain($one->id, $two->id);
});

it('keeps what a signal said while the whole of its burst was in view', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    // Six failures, all inside the 26 hours the run reads.
    $events = sigBurst(sigInstall(), [93500, 93380, 93260, 93140, 93020, 92900]);
    [$before] = sigRun('failed_login_burst');
    $evidence = array_map(fn (Signal $s): string => $s->evidence, $before);

    expect($evidence[0])->toStartWith('6 failed logins in 10 minutes from one address (')->toContain(', starting ');

    // Later the first three have left it, and a failure from the address brings it into a run again.
    Carbon::setTestNow(now()->addSeconds(400));
    sigFailure(sigInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']), now()->subSeconds(60), 'later', ['ip_hash' => str_repeat('c', 64)]);
    [$after, $touched] = sigRun('failed_login_burst');

    expect($touched)->toBeGreaterThan(0)
        ->and(Signal::query()->where('kind', 'failed_login_burst')->orderBy('id')->pluck('evidence')->all())->toBe($evidence)
        ->and(Signal::query()->where('kind', 'failed_login_burst')->orderBy('id')->first()->context['first_event'])->toBe($events[0]->id);
});

it('says the figures are the least there were when a burst began before the run reads', function (int $earlier, string $start): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    // The run reads from 93600 seconds ago. One failure before that, then three after it.
    sigBurst(sigInstall(), [$earlier, 93540, 93420, 93300]);

    [$signals] = sigRun('failed_login_burst');

    expect($signals)->toHaveCount(1)
        ->and($signals[0]->evidence)->toStartWith($start)
        ->toContain(str_starts_with($start, 'At least') ? 'trying at least 2 usernames, under way by ' : 'trying 2 usernames, starting ');
})->with([
    'ten minutes before the first one read' => [94140, 'At least 3 failed logins in 10 minutes '],
    'a second too early to share a window with it' => [94141, '3 failed logins in 10 minutes '],
]);

/** Failures a minute apart from one address, from so many seconds ago to so many. */
function sigAttack(Install $install, int $from, int $to, string $name): array
{
    return array_map(fn (int $ago): Event => sigFailure($install, now()->subSeconds($ago), $name, ['ip_hash' => str_repeat('c', 64)]), range($from, $to, 60));
}

/** The newest signal after a run. */
function sigNewest(): Signal
{
    sigRaised('failed_login_burst');

    return Signal::query()->where('kind', 'failed_login_burst')->orderByDesc('last_seen_at')->firstOrFail();
}

it('states the whole of an attack that has outlasted what a run reads', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2, 'rollcall.signals.lookback_hours' => 1]);
    $one = sigInstall();
    $two = sigInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    // Another address, and an earlier attack from this one, are no part of it.
    sigBurst($one, [20000, 19990, 19980]);
    sigFailure($one, now()->subSeconds(1800), 'other', ['ip_hash' => str_repeat('d', 64)]);
    $events = sigAttack($one, 3000, 60, 'first');
    sigNewest();

    Carbon::setTestNow(now()->addSeconds(3000));
    $events = [...$events, ...sigAttack($two, 3000, 0, 'second')];
    sigNewest();

    Carbon::setTestNow(now()->addSeconds(3000));
    $events = [...$events, ...sigAttack($two, 2940, 0, 'third')];
    $last = sigNewest();

    expect($last->evidence)->toStartWith('151 failed logins over 150 minutes from one address (')
        ->toContain('trying 3 usernames, starting '.$events[0]->occurred_at->copy()->setTimezone('America/Chicago')->format('M j g:i a').'.')
        ->and($last->context)->toEqual([
            'first_event' => $events[0]->id, 'installs' => [$one->id, $two->id],
            'started_at' => $events[0]->occurred_at->toIso8601ZuluString(), 'ended_at' => $events[150]->occurred_at->toIso8601ZuluString(),
        ]);
});

it('goes on saying its figures are the least there were when it never saw the start', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2, 'rollcall.signals.lookback_hours' => 1]);
    $install = sigInstall();
    sigAttack($install, 5400, 60, 'first');
    $started = sigNewest()->context['started_at'];

    Carbon::setTestNow(now()->addSeconds(3000));
    sigAttack($install, 3000, 0, 'second');
    $last = sigNewest();

    // The first run read the sixty failures of its hour, and the second added fifty-one to them.
    expect($last->evidence)->toStartWith('At least 111 failed logins over 110 minutes from one address (')
        ->toContain('trying at least 2 usernames, under way by ')
        ->and($last->context['started_at'])->toBe($started)
        ->and($last->context['partial'])->toBeTrue();
});

it('keeps bursts apart that share no window', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    $install = sigInstall();
    sigBurst($install, [3000, 2990, 2980]);
    sigBurst($install, [100, 90, 80, 70]);

    [$signals] = sigRun('failed_login_burst');

    expect(array_map(fn (Signal $s): string => Str::before($s->evidence, ' from'), $signals))
        ->toEqualCanonicalizing(['3 failed logins in 10 minutes', '4 failed logins in 10 minutes']);
});

it('ends a burst at the last window that holds more than the limit', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    // The last shares a window with the third alone, so it is no part of the burst of three.
    $events = sigBurst(sigInstall(), [1300, 1290, 1280, 685]);

    [$signals] = sigRun('failed_login_burst');

    expect($signals)->toHaveCount(1)
        ->and($signals[0]->evidence)->toStartWith('3 failed logins in 10 minutes ')
        ->and($signals[0]->context['ended_at'])->toBe($events[2]->occurred_at->toIso8601ZuluString());
});

it('brings what a signal says up to date as its burst grows', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    $install = sigInstall();
    sigBurst($install, [100, 90, 80]);
    sigRaised('failed_login_burst');
    sigBurst($install, [70]);

    expect(sigRaised('failed_login_burst')[0]->evidence)->toStartWith('4 failed logins in 10 minutes ');
});

it('keeps what a signal said when its burst has no recorded start and the run cannot see one', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    // The run reads from 93600 seconds ago: one failure before that, then three after it.
    $install = sigInstall();
    sigBurst($install, [93660, 93540, 93420, 93300]);
    $signal = sigRaised('failed_login_burst')[0];
    // As a signal raised before the start and end of a burst were recorded.
    $signal->forceFill(['evidence' => 'What was said first.', 'context' => ['first_event' => 1]])->save();

    expect(sigRaised('failed_login_burst')[0]->evidence)->toBe('What was said first.');
});

it('counts one of anything in the singular', function (): void {
    config(['rollcall.signals.failed_burst_count' => 0, 'rollcall.signals.failed_burst_minutes' => 1]);
    sigBurst(sigInstall(), [10]);

    expect(sigRaised('failed_login_burst')[0]->evidence)->toStartWith('1 failed login in 1 minute from one address (')
        ->toContain(', trying 1 username, starting ');
});

it('rounds the length of a long burst up to a whole minute', function (int $seconds, string $length): void {
    config(['rollcall.signals.failed_burst_count' => 1]);
    // Two overlapping windows of two.
    sigBurst(sigInstall(), [$seconds + 10, $seconds - 290, 10]);

    expect(sigRaised('failed_login_burst')[0]->evidence)->toStartWith("3 failed logins {$length} from one address (");
})->with([
    'ten minutes exactly' => [600, 'in 10 minutes'],
    'a second over' => [601, 'over 11 minutes'],
]);

it('looks back a day for a burst in a normal run, and from the start in a backfill', function (): void {
    config(['rollcall.signals.failed_burst_count' => 2]);
    $install = sigInstall();
    sigBurst($install, [3600, 3590], ['received_at' => now()->subHour()]);
    sigBurst($install, [3580]);

    expect(sigRaised('failed_login_burst'))->toHaveCount(1);

    Signal::query()->delete();

    expect(sigRun('failed_login_burst', null, now()->subDays(3))[0])->toHaveCount(1);

    Signal::query()->delete();

    expect(sigRun('failed_login_burst', null, now()->subSeconds(3595))[0])->toBe([]);
});

// ---- Raising and scoring ----

it('keeps one signal per finding, moving only when it was last seen', function (): void {
    $raise = fn (SignalEngine $engine, Carbon $at, string $evidence): mixed => new ReflectionMethod($engine, 'raise')
        ->invoke($engine, 'off_hours', null, null, 1, 'b'.str_repeat('a', 200), $evidence, ['n' => 1], $at);
    $engine = new SignalEngine;
    $first = now()->subHour();

    $signal = $raise($engine, $first, 'b'.str_repeat('a', 2100));
    $raise($engine, $first->copy()->subHour(), 'earlier');

    expect($signal->fresh()->only(['fingerprint', 'weight', 'context']))->toBe(['fingerprint' => 'b'.str_repeat('a', 127), 'weight' => 1, 'context' => ['n' => 1]])
        ->and($signal->evidence)->toBe('b'.str_repeat('a', 1999))
        ->and($signal->fresh()->evidence)->toBe('earlier')
        ->and([$signal->fresh()->first_seen_at->timestamp, $signal->fresh()->last_seen_at->timestamp])->toBe([$first->timestamp, $first->timestamp]);

    $raise($engine, now(), 'later');

    expect([$signal->fresh()->first_seen_at->timestamp, $signal->fresh()->last_seen_at->timestamp])->toBe([$first->timestamp, now()->timestamp])
        ->and(Signal::query()->count())->toBe(1)
        ->and(new ReflectionProperty($engine, 'created')->getValue($engine))->toHaveCount(1);
});

it('names an address by the first eight characters of its hash', function (): void {
    expect(sigPrivate('where', 'residential', null, null, '0123456789abcdef'))->toBe('residential, address 01234567');
});

it('reads an id that is no number as no one', function (): void {
    expect(SignalEngine::scores(['abc']))->toBe([]);
});

it('scores no one when asked about no one', function (): void {
    expect(SignalEngine::scores([]))->toBe([]);
});

it('loads an account whose id is the person of one already loaded', function (): void {
    $install = sigInstall();
    $make = fn (int $id, int $person, int $user): Account => Account::forceCreate([
        'id' => $id, 'install_id' => $install->id, 'wp_user_id' => $user, 'first_seen_at' => now(),
        'identity_id' => Identity::forceCreate(['id' => $person, 'display_name' => "Person $user"])->id,
    ]);
    $make(9001, 9002, 1);
    $make(9002, 9003, 2);
    $engine = new SignalEngine;
    $load = new ReflectionMethod($engine, 'loadIdentities');
    $load->invoke($engine, [9001]);
    $load->invoke($engine, [9002]);
    // One already loaded is not read again.
    Account::query()->whereKey(9001)->update(['identity_id' => 9003]);
    $load->invoke($engine, [9001]);

    expect(new ReflectionProperty($engine, 'identityOf')->getValue($engine))->toBe([9001 => 9002, 9002 => 9003]);
});

it('goes on past a rule that fails, and names it', function (): void {
    Exceptions::fake();
    [$install] = makeInstall();
    $install->forceFill(['last_ping_at' => now()->subHour()])->save();
    Event::query()->getConnection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'from "sessions"')) {
            throw new RuntimeException('sessions are broken');
        }
    });

    $result = app(SignalEngine::class)->run();

    expect($result['failed'])->toBe(['concurrent_sessions'])
        ->and($result['created'][0]->kind ?? null)->toBe('install_silent');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'sessions are broken');
});

it('checks what arrived since a given time', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['event' => 'superadmin.granted', 'roles' => []]),
    ]]))->assertStatus(202);
    $arrived = now();
    $this->travel(3)->hours();

    $found = fn (?Carbon $from): bool => app(SignalEngine::class)->run(receivedFrom: $from)['failed'] === []
        && Signal::query()->where('kind', 'privilege_escalation')->exists();

    expect($found(null))->toBeFalse()->and($found($arrived->copy()->subMinute()))->toBeTrue();
});

it('marks what a backfill raises, so that no other run sends it', function (bool $backfill): void {
    sigInstall(['last_ping_at' => now()->subHour()]);

    $created = app(SignalEngine::class)->run(null, $backfill ? now()->subDay() : null)['created'];

    expect(array_map(fn (Signal $s): array => [$s->kind, $s->fresh()->backfill], $created))->toBe([['install_silent', $backfill]]);
})->with(['a backfill' => [true], 'a run' => [false]]);
