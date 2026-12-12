<?php

use App\Mail\AlertMail;
use App\Models\Account;
use App\Models\AlertNotification;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Install;
use App\Models\KnownNetwork;
use App\Models\Signal;
use App\Models\User;
use App\Services\AlertDispatcher;
use App\Services\GeoIp;
use App\Services\IpClassifier;
use App\Services\SignalEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeGeoIp;

function at(string $central): string
{
    return Carbon::parse($central, 'America/Chicago')->utc()->format('Y-m-d\TH:i:s.u\Z');
}

function ago(int $minutes): string
{
    return now()->subMinutes($minutes)->utc()->format('Y-m-d\TH:i:s.u\Z');
}

function ship(Install $install, string $key, array $events, ?int $seq = null): void
{
    static $sequences = [];
    $sequences[$install->id] = $seq ?? (($sequences[$install->id] ?? 0) + 1);
    signedPost('/api/v1/events', $install, $key, envelope($sequences[$install->id], ['events' => $events]))->assertStatus(202);
}

function runSignals(): array
{
    return app(SignalEngine::class)->run();
}

function kinds(): array
{
    return Signal::orderBy('id')->pluck('kind')->all();
}

beforeEach(function (): void {
    Mail::fake();
    $this->app->instance(GeoIp::class, new FakeGeoIp([
        '198.51.100.10' => ['city' => 'Little Rock', 'region' => 'AR', 'lat' => 34.7465, 'lon' => -92.2896, 'asn_org' => 'Example Cable Company'],
        '198.51.100.20' => ['city' => 'London', 'region' => 'ENG', 'lat' => 51.5072, 'lon' => -0.1276, 'asn_org' => 'Example Hosting Ltd'],
        '198.51.100.30' => ['city' => 'Conway', 'region' => 'AR', 'lat' => 35.0887, 'lon' => -92.4421, 'asn_org' => 'Comcast Cable'],
    ]));
});

it('classifies networks by owner name when no known network matches', function (): void {
    $classifier = app(IpClassifier::class);

    expect($classifier->classify('198.51.100.30'))->toBe('residential')
        ->and($classifier->classify('198.51.100.20'))->toBe('hosting')
        ->and($classifier->guessFromOwner('Example Regional University'))->toBe('unknown');

    KnownNetwork::create(['cidr' => '198.51.100.0/27', 'label' => 'Example office', 'ip_class' => 'uams']);
    $classifier->forget();
    expect($classifier->classify('198.51.100.20'))->toBe('uams');
});

it('stores location with each event at ingest', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['ip' => '198.51.100.10'])]);

    $e = Event::first();
    expect($e->geo_city)->toBe('Little Rock')->and($e->asn_org)->toBe('Example Cable Company')->and($e->ip_class)->toBe('unknown');
});

it('flags impossible travel between two cities, not within one', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [
        sampleEvent(['ip' => '198.51.100.10', 'occurred_at' => ago(40)]),
        sampleEvent(['ip' => '198.51.100.20', 'occurred_at' => ago(10)]),
    ]);

    runSignals();

    $s = Signal::where('kind', 'impossible_travel')->first();
    expect($s)->not->toBeNull()
        ->and($s->weight)->toBe(8)
        ->and($s->evidence)->toContain('Little Rock')->toContain('London')->not->toContain('198.51.100');
});

it('flags impossible travel against a login received in an earlier run', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['ip' => '198.51.100.10', 'occurred_at' => ago(40)])]);

    // The first login is no longer fresh, so only the previous-login lookup can pair it.
    $this->travel(35)->minutes();
    ship($install, $key, [sampleEvent(['ip' => '198.51.100.20', 'occurred_at' => ago(0)])]);

    runSignals();

    expect(Signal::where('kind', 'impossible_travel')->first()?->evidence)
        ->toContain('Little Rock')->toContain('London');
});

it('flags concurrent sessions from different addresses and browsers', function (): void {
    [$install, $key] = makeInstall();
    KnownNetwork::create(['cidr' => '192.0.2.0/24', 'label' => 'Example office', 'ip_class' => 'uams']);
    app(IpClassifier::class)->forget();
    signedPost('/api/v1/sessions', $install, $key, envelope(1, [
        'census' => ['taken_at' => ago(0), 'complete' => true],
        'sessions' => [
            sampleSession(['ip' => '192.0.2.40', 'login_at' => ago(120)]),
            sampleSession(['ip' => '198.51.100.30', 'login_at' => ago(30), 'user_agent' => 'Mozilla/5.0 (Macintosh) Gecko/20100101 Firefox/130.0']),
        ],
    ]))->assertStatus(202);

    runSignals();

    expect(Signal::where('kind', 'concurrent_ips')->value('weight'))->toBe(6)
        ->and(Signal::where('kind', 'concurrent_agents')->exists())->toBeTrue();
});

it('flags a first login from a new kind of network, but not a first login ever', function (): void {
    [$install, $key] = makeInstall();
    // History is what arrived when it happened, so the first login is sent five days ago.
    $this->travel(-5)->days();
    ship($install, $key, [sampleEvent(['ip' => '198.51.100.10', 'occurred_at' => ago(1)])]);
    runSignals();
    expect(Signal::where('kind', 'new_network')->count())->toBe(0);
    $this->travel(5)->days();

    ship($install, $key, [sampleEvent(['ip' => '198.51.100.30', 'occurred_at' => ago(5)])]);
    runSignals();
    expect(Signal::where('kind', 'new_network')->count())->toBe(1);
});

it('flags overnight and weekend logins but not weekday working hours', function (): void {
    $this->travelTo(Carbon::parse('2026-09-30 12:00', 'America/Chicago'));
    [$install, $key] = makeInstall();
    ship($install, $key, [
        sampleEvent(['occurred_at' => at('2026-09-30 02:10')]),
        sampleEvent(['occurred_at' => at('2026-09-30 10:15')]),
        sampleEvent(['occurred_at' => at('2026-09-27 10:15')]),
    ]);

    runSignals();

    $evidence = Signal::where('kind', 'off_hours')->pluck('evidence')->implode(' | ');
    expect(Signal::where('kind', 'off_hours')->count())->toBe(2)
        ->and($evidence)->toContain('Wed 2:10 am')->toContain('(overnight)')->toContain('Sun 10:15 am')->not->toContain('Wed 10:15');
});

it('flags the first login after 120 days', function (): void {
    [$install, $key] = makeInstall();
    $this->travel(-130)->days();
    ship($install, $key, [sampleEvent(['occurred_at' => ago(1)])]);
    $this->travel(130)->days();
    ship($install, $key, [sampleEvent(['occurred_at' => ago(3)])]);

    runSignals();

    expect(Signal::where('kind', 'dormant_reactivated')->value('evidence'))->toMatch('/First login in 1(29|30) days/');
});

it('flags failures followed by a success from a new address', function (): void {
    [$install, $key] = makeInstall();
    $fail = fn (int $m): array => sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.7', 'occurred_at' => ago($m), 'meta' => ['username' => 'rmarlowe', 'username_exists' => true]]);
    ship($install, $key, [$fail(9), $fail(8), $fail(7), sampleEvent(['ip' => '203.0.113.7', 'occurred_at' => ago(6)])]);

    runSignals();

    expect(Signal::where('kind', 'fail_then_success')->value('weight'))->toBe(5);
});

it('flags one address used by three people, except shared office ranges', function (): void {
    [$install, $key] = makeInstall();
    $login = fn (int $user, string $ip): array => sampleEvent(['user_id' => $user, 'user_login' => 'u'.$user, 'user_email_hash' => hash('sha256', 'u'.$user), 'ip' => $ip, 'occurred_at' => ago(20)]);
    ship($install, $key, [$login(1, '198.51.100.30'), $login(2, '198.51.100.30'), $login(3, '198.51.100.30')]);
    KnownNetwork::create(['cidr' => '192.0.2.0/24', 'label' => 'Example office', 'ip_class' => 'uams']);
    app(IpClassifier::class)->forget();
    ship($install, $key, [$login(4, '192.0.2.5'), $login(5, '192.0.2.5'), $login(6, '192.0.2.5')]);

    runSignals();

    expect(Signal::where('kind', 'ip_many_accounts')->count())->toBe(3)
        ->and(Signal::where('kind', 'ip_many_accounts')->first()->evidence)->toContain('3 people');
});

it('flags an application password used from a new address', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [
        sampleEvent(['ip' => '198.51.100.10', 'occurred_at' => ago(60 * 24)]),
        sampleEvent(['event' => 'app_password.used', 'ip' => '198.51.100.20', 'object_type' => 'app_password', 'object_label' => 'Deploy script', 'occurred_at' => ago(2)]),
    ]);

    runSignals();

    expect(Signal::where('kind', 'app_password_new_ip')->value('evidence'))->toContain('Deploy script');
});

it('records broad admin access as inventory, not an alert', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['event' => 'superadmin.granted', 'roles' => []])]);

    runSignals();

    expect(Signal::where('kind', 'broad_admin')->value('weight'))->toBe(2)
        ->and(Signal::alertable()->where('kind', 'broad_admin')->count())->toBe(0);
});

it('flags privilege escalation and emails an alert once', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['event' => 'user.role_changed', 'object_type' => 'user', 'object_label' => 'rmarlowe', 'meta' => ['from' => ['editor'], 'to' => ['administrator']]])]);

    $first = runSignals();
    app(AlertDispatcher::class)->dispatch($first['created']);
    $second = runSignals();
    app(AlertDispatcher::class)->dispatch($second['created']);

    expect(Signal::where('kind', 'privilege_escalation')->value('weight'))->toBe(6)
        ->and($second['created'])->toBe([])
        ->and(AlertNotification::where('kind', 'privilege_escalation')->count())->toBe(1);
    Mail::assertSent(AlertMail::class, fn (AlertMail $m): bool => str_contains($m->subjectLine, 'Privilege escalation') && $m->hasTo('alerts@example.org'));
});

it('emails an alert when a site reports an account created as an administrator', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['event' => 'user.created', 'roles' => ['administrator'], 'meta' => []])]);

    app(AlertDispatcher::class)->dispatch(runSignals()['created']);

    expect(Signal::where('kind', 'privilege_escalation')->count())->toBe(1);
    Mail::assertSent(AlertMail::class, fn (AlertMail $m): bool => str_contains($m->subjectLine, 'Privilege escalation'));
});

it('flags platform changes except by people marked Web Services', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['event' => 'plugin.installed', 'object_type' => 'plugin', 'object_label' => 'Example Forms'])]);
    runSignals();
    expect(Signal::where('kind', 'platform_change')->count())->toBe(1);

    Account::firstOrFail()->identity->forceFill(['is_web_services' => true])->save();
    ship($install, $key, [sampleEvent(['event' => 'file.edited', 'object_type' => 'file', 'object_label' => 'theme/functions.php'])]);
    runSignals();
    expect(Signal::where('kind', 'platform_change')->count())->toBe(1);
});

it('files a Roll Call class change under platform and flags it unless the person is Web Services', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['event' => 'rollcall.classes_changed', 'roles' => ['administrator'], 'meta' => ['from' => [], 'to' => ['content', 'platform']]])]);

    $event = Event::sole();
    expect($event->event_class)->toBe('platform');

    runSignals();
    $signal = Signal::where('kind', 'platform_change')->sole();
    expect($signal->weight)->toBe(5)
        ->and($signal->evidence)->toContain('rmarlowe')->toContain('from none to content, platform');

    $this->actingAs(User::factory()->create())->get('/activity')->assertOk()
        ->assertSee('rollcall.classes_changed')->assertSee('event classes off: content, platform (was none)');

    Account::firstOrFail()->identity->forceFill(['is_web_services' => true])->save();
    ship($install, $key, [sampleEvent(['event' => 'rollcall.classes_changed', 'meta' => ['from' => ['content', 'platform'], 'to' => []]])]);
    runSignals();
    expect(Signal::where('kind', 'platform_change')->count())->toBe(1);
});

it('flags a silent install and a failed-login burst', function (): void {
    [$install, $key] = makeInstall();
    $install->forceFill(['last_ping_at' => now()->subMinutes(20)])->save();
    $burst = array_map(fn ($i): array => sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.99', 'occurred_at' => now()->subSeconds(500 - $i * 9)->utc()->format('Y-m-d\TH:i:s.u\Z'), 'meta' => ['username' => 'admin', 'username_exists' => false]]), range(1, 52));
    ship($install, $key, $burst);

    runSignals();

    expect(Signal::where('kind', 'install_silent')->count())->toBe(1)
        ->and(Signal::where('kind', 'failed_login_burst')->count())->toBe(1)
        ->and(Signal::where('kind', 'failed_login_burst')->value('evidence'))->toContain('failed logins in 10 minutes');
});

it('is idempotent: a second run creates nothing new', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [
        sampleEvent(['ip' => '198.51.100.10', 'occurred_at' => ago(40)]),
        sampleEvent(['ip' => '198.51.100.20', 'occurred_at' => ago(10)]),
    ]);

    $first = count(runSignals()['created']);
    $second = count(runSignals()['created']);

    expect($first)->toBeGreaterThan(0)->and($second)->toBe(0);
});

it('does not email alerts for old findings from a backfill, and posts to Teams when configured', function (): void {
    config(['rollcall.alerts.teams_webhook' => 'https://example.org/teams-webhook']);
    Http::fake(['example.org/*' => Http::response('1', 200)]);
    [$install, $key] = makeInstall();
    ship($install, $key, [sampleEvent(['event' => 'superadmin.granted', 'roles' => [], 'occurred_at' => ago(60 * 24 * 3)])]);

    $old = app(SignalEngine::class)->run(null, now()->subDays(5));
    app(AlertDispatcher::class)->dispatch($old['created']);
    Mail::assertNothingSent();

    ship($install, $key, [sampleEvent(['event' => 'superadmin.granted', 'roles' => []])]);
    app(AlertDispatcher::class)->dispatch(runSignals()['created']);
    Mail::assertSent(AlertMail::class);
    Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Privilege escalation'));
});

it('sends a score alert once a day when a person crosses the threshold', function (): void {
    [$install, $key] = makeInstall();
    ship($install, $key, [
        sampleEvent(['ip' => '198.51.100.10', 'occurred_at' => ago(40)]),
        sampleEvent(['ip' => '198.51.100.20', 'occurred_at' => ago(10)]),
        sampleEvent(['event' => 'plugin.installed', 'object_label' => 'Example Forms', 'object_type' => 'plugin']),
    ]);

    app(AlertDispatcher::class)->dispatch(runSignals()['created']);

    expect(AlertNotification::where('kind', 'score')->count())->toBe(1)
        ->and(Identity::first()->score())->toBeGreaterThanOrEqual(8);
});
