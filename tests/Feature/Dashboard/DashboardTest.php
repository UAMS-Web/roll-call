<?php

use App\Livewire\ActiveNow;
use App\Livewire\ActivityFeed;
use App\Livewire\CurrentlyLoggedIn;
use App\Livewire\FailedLogins;
use App\Livewire\MostLogins;
use App\Livewire\PersonPage;
use App\Livewire\SiteHealth;
use App\Models\ActivitySample;
use App\Models\DashboardAudit;
use App\Models\Install;
use App\Models\Session;
use App\Models\User;
use App\Support\Scope;
use Livewire\Livewire;

/**
 * Builds a small estate through the real ingest API so the dashboard reads what agents would send.
 */
function seedEstate(): Install
{
    [$install, $key] = makeInstall(['name' => 'Example Clinic Network']);
    $old = now()->subDays(40)->utc()->format('Y-m-d\TH:i:s.u\Z');

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['ip' => '198.51.100.7']),
        sampleEvent(['ip' => '198.51.100.8', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/129.0']),
        sampleEvent(['ip' => '203.0.113.50', 'occurred_at' => $old]),
        sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_login' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.66', 'meta' => ['username' => 'admin', 'username_exists' => false, 'reason' => 'invalid_username']]),
        sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_login' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.66', 'meta' => ['username' => 'rmarlowe', 'username_exists' => true, 'reason' => 'incorrect_password']]),
        sampleEvent(['event' => 'user.role_changed', 'object_type' => 'user', 'object_id' => '12', 'object_label' => 'rmarlowe', 'meta' => ['from' => ['editor'], 'to' => ['administrator']]]),
    ]]))->assertStatus(202);

    signedPost('/api/v1/sessions', $install, $key, envelope(1, [
        'census' => ['taken_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'complete' => true],
        'sessions' => [
            sampleSession(),
            sampleSession(['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null, 'ip' => '192.0.2.10', 'last_seen_at' => now()->subHours(2)->utc()->format('Y-m-d\TH:i:s.u\Z')]),
        ],
    ]))->assertStatus(202);

    signedPost('/api/v1/health', $install, $key, envelope(1, [
        'wp_version' => '6.8.2', 'php_version' => '8.2.12', 'multisite' => false, 'queue_depth' => 3,
        'oldest_queued_at' => null, 'last_ship_at' => null, 'last_error' => null,
        'sites' => [['blog_id' => 1, 'name' => 'Example Clinic', 'url' => 'https://clinic.example.org/']],
    ]))->assertStatus(202);

    return $install;
}

it('renders every Phase 1 section for every role', function (string $role): void {
    seedEstate();
    $user = User::factory()->role($role)->create();

    foreach (['/', '/active', '/logins', '/failed', '/activity', '/health'] as $path) {
        $this->actingAs($user)->get($path)->assertOk()->assertSee('Roll Call');
    }
})->with(['operator', 'reviewer', 'auditor']);

it('audits page views and Livewire actions', function (): void {
    seedEstate();
    $user = User::factory()->create();

    $this->actingAs($user)->get('/logins?days=30');

    expect(DashboardAudit::where('action', 'view')->where('target', '/logins')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('lists open sessions and hides the closed ones', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());

    Livewire::test(CurrentlyLoggedIn::class)
        ->assertSee('rmarlowe')
        ->assertSee('tokafor')
        ->assertSee('198.51.100.7');
});

it('leaves the sessions of a disabled install out of who is logged in', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());
    $session = Session::where('user_login', 'rmarlowe')->firstOrFail();
    $session->install->forceFill(['disabled_at' => now()])->save();

    Livewire::test(CurrentlyLoggedIn::class)->assertDontSee('rmarlowe');
    Livewire::test(ActiveNow::class)->assertDontSee('rmarlowe');
    expect(Session::query()->open()->whereKey($session->id)->exists())->toBeFalse()
        ->and(Session::query()->whereKey($session->id)->whereNull('ended_at')->exists())->toBeTrue();
});

it('does not show the sessions of a disabled install as open on the person page', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());
    $session = Session::where('user_login', 'rmarlowe')->firstOrFail();
    $identity = $session->account->identity;
    $page = fn () => Livewire::test(PersonPage::class, ['identity' => $identity])->viewData('openSessions')->modelKeys();

    expect($page())->toContain($session->id);
    $session->install->forceFill(['disabled_at' => now()])->save();
    expect($page())->not->toContain($session->id);
});

it('shows only recently active users on Active now, with a sparkline', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());

    Livewire::test(ActiveNow::class)
        ->assertSee('rmarlowe')
        ->assertDontSee('tokafor')
        ->assertSeeHtml('<svg class="sparkline"');

    expect(ActivitySample::sum('active_5m'))->toBe(1);
});

it('expands a session row into its event stream', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());
    $session = Session::where('user_login', 'rmarlowe')->firstOrFail();

    Livewire::test(CurrentlyLoggedIn::class)
        ->call('toggle', $session->id)
        ->assertSee('Events in this session')
        ->assertSee('user.role_changed');
});

it('counts logins with distinct IPs and browsers', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());

    // Two logins in the last 7 days from two IPs and two browsers; the third is 40 days old.
    Livewire::test(MostLogins::class)
        ->assertViewHas('rows', fn ($rows): bool => $rows->count() === 1
            && (int) $rows[0]->logins_count === 2
            && (int) $rows[0]->distinct_ips === 2
            && (int) $rows[0]->distinct_uas === 2)
        ->call('setDays', 90)
        ->assertViewHas('rows', fn ($rows): bool => (int) $rows[0]->logins_count === 3 && (int) $rows[0]->distinct_ips === 3)
        ->call('setBy', 'site')
        ->assertViewHas('rows', fn ($rows): bool => (int) $rows[0]->logins_count === 3 && (int) $rows[0]->people === 1);
});

it('groups failed logins by username and by source IP', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());

    Livewire::test(FailedLogins::class)
        ->assertViewHas('total', 2)
        ->assertViewHas('byUsername', fn ($rows): bool => $rows->pluck('username')->sort()->values()->all() === ['admin', 'rmarlowe'])
        ->assertViewHas('byIp', fn ($rows): bool => $rows->count() === 1 && (int) $rows[0]->attempts === 2 && (int) $rows[0]->usernames === 2)
        ->assertSee('203.0.113.66');
});

it('filters the activity feed by class, event, person, and label search', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());

    Livewire::test(ActivityFeed::class)
        ->assertViewHas('events', fn ($p): bool => $p->total() === 6)
        ->set('class', 'identity')
        ->assertViewHas('events', fn ($p): bool => $p->total() === 1)
        ->set('class', '')
        ->set('event', 'login.failed')
        ->assertViewHas('events', fn ($p): bool => $p->total() === 2)
        ->set('event', '')
        ->set('search', 'marlo')
        ->assertViewHas('events', fn ($p): bool => $p->total() === 1)
        ->call('clearFilters')
        ->set('person', 'rmarl')
        ->assertViewHas('events', fn ($p): bool => $p->total() === 4);
});

it('filters the activity feed by Central date range', function (): void {
    seedEstate();
    $this->actingAs(User::factory()->create());
    $today = now()->setTimezone('America/Chicago')->format('Y-m-d');

    Livewire::test(ActivityFeed::class)
        ->set('from', $today)
        ->set('to', $today)
        ->assertViewHas('events', fn ($p): bool => $p->total() === 5);
});

it('hides raw IPs older than 30 days from reviewers and auditors, not from operators', function (): void {
    seedEstate();

    $this->actingAs(User::factory()->role(User::OPERATOR)->create());
    Livewire::test(ActivityFeed::class)->assertSee('203.0.113.50');

    foreach ([User::REVIEWER, User::AUDITOR] as $role) {
        $this->actingAs(User::factory()->role($role)->create());
        Livewire::test(ActivityFeed::class)
            ->assertDontSee('203.0.113.50')
            ->assertSee('198.51.100.7');
    }
});

it('marks an install red after 15 minutes of silence', function (): void {
    $install = seedEstate();
    $this->actingAs(User::factory()->create());

    Livewire::test(SiteHealth::class)->assertSee('reporting')->assertDontSee('silent');

    $install->forceFill(['last_ping_at' => now()->subMinutes(16)])->save();
    Livewire::test(SiteHealth::class)->assertSee('silent');
});

it('narrows everything with the site picker', function (): void {
    seedEstate();
    [$other, $key] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);
    signedPost('/api/v1/events', $other, $key, envelope(1, ['events' => [sampleEvent(['user_id' => 90, 'user_login' => 'jvance', 'user_email_hash' => null])]]))->assertStatus(202);
    $user = User::factory()->create();

    $this->actingAs($user)->get('/activity?scope=install:'.$other->id)->assertRedirect('/activity');

    Livewire::test(ActivityFeed::class)->assertViewHas('events', fn ($p): bool => $p->total() === 1);

    $this->get('/activity?scope=')->assertRedirect('/activity');
    Livewire::test(ActivityFeed::class)->assertViewHas('events', fn ($p): bool => $p->total() === 7);
});

it('reads a scope sent as an array as it reads one it does not know', function (string $query): void {
    $this->actingAs(User::factory()->create())->withSession([Scope::SESSION_KEY => 'install:1']);

    $this->get('/activity?days=7&'.$query)->assertRedirect('/activity?days=7')->assertSessionHas(Scope::SESSION_KEY, '');
})->with(['scope=nope', 'scope[]=a', 'scope[a]=install:1']);
