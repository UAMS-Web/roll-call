<?php

use App\Livewire\MostLogins;
use App\Livewire\SiteHealth;
use App\Livewire\SitePage;
use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Install;
use App\Models\Signal;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * A multisite install with two sites, plus a second install, through the real ingest API.
 * rmarlowe works on blog 1 (the site under test); jvance only on blog 2; tokafor only on the other install.
 *
 * @return array{0: Site, 1: Site, 2: Install}
 */
function seedSites(): array
{
    [$install, $key] = makeInstall(['name' => 'Example Clinic Network']);
    $old = now()->subDays(40)->utc()->format('Y-m-d\TH:i:s.u\Z');
    $jvanceHash = hash_hmac('sha256', 'jvance@example.org', 'test-email-salt-0123456789abcdef0123');
    $jvance = ['user_id' => 40, 'user_login' => 'jvance', 'user_email_hash' => $jvanceHash, 'roles' => ['author']];

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['ip' => '198.51.100.7']),
        sampleEvent(['ip' => '198.51.100.8', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/129.0']),
        sampleEvent(['ip' => '203.0.113.50', 'occurred_at' => $old]),
        sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_login' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.66', 'meta' => ['username' => 'admin', 'username_exists' => false, 'reason' => 'invalid_username']]),
        sampleEvent(['blog_id' => 2, 'ip' => '192.0.2.40'] + $jvance),
        sampleEvent(['blog_id' => 2, 'event' => 'post.published', 'object_type' => 'post', 'object_id' => '77', 'object_label' => 'Pharmacy Hours Notice', 'ip' => '192.0.2.40'] + $jvance),
        sampleEvent(['blog_id' => 2, 'event' => 'login.failed', 'user_id' => null, 'user_login' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.77', 'meta' => ['username' => 'pharmacybot', 'username_exists' => false, 'reason' => 'invalid_username']]),
    ]]))->assertStatus(202);

    signedPost('/api/v1/sessions', $install, $key, envelope(1, [
        'census' => ['taken_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'complete' => true],
        'sessions' => [
            sampleSession(),
            sampleSession(['user_id' => 40, 'user_login' => 'jvance', 'user_email_hash' => $jvanceHash, 'roles_by_blog' => ['2' => ['author']], 'ip' => '192.0.2.41']),
        ],
    ]))->assertStatus(202);

    signedPost('/api/v1/health', $install, $key, envelope(1, [
        'wp_version' => '6.8.2', 'php_version' => '8.2.12', 'multisite' => true, 'queue_depth' => 3,
        'oldest_queued_at' => null, 'last_ship_at' => null, 'last_error' => null,
        'sites' => [
            ['blog_id' => 1, 'name' => 'Example Clinic', 'url' => 'https://clinic.example.org/'],
            ['blog_id' => 2, 'name' => 'Example Pharmacy', 'url' => 'https://clinic.example.org/pharmacy/'],
        ],
    ]))->assertStatus(202);

    // Another install with its own blog 1: same blog ID, different site.
    [$other, $otherKey] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);
    signedPost('/api/v1/events', $other, $otherKey, envelope(1, ['events' => [
        sampleEvent(['user_id' => 90, 'user_login' => 'tokafor', 'user_email_hash' => null, 'ip' => '192.0.2.90']),
    ]]))->assertStatus(202);

    // Multiple-IP signals: one for rmarlowe (role on blog 1), one for jvance (role on blog 2 only).
    foreach (['rmarlowe' => 'Seen from residential and campus at once.', 'jvance' => 'Pharmacy-only person seen twice.'] as $login => $evidence) {
        Signal::create([
            'identity_id' => Account::where('user_login', $login)->value('identity_id'),
            'kind' => 'concurrent_ips', 'weight' => 6, 'fingerprint' => 'test:'.$login,
            'evidence' => $evidence, 'first_seen_at' => now()->subMinutes(30), 'last_seen_at' => now()->subMinutes(5),
        ]);
    }

    return [
        Site::where('install_id', $install->id)->where('blog_id', 1)->firstOrFail(),
        Site::where('install_id', $install->id)->where('blog_id', 2)->firstOrFail(),
        $other,
    ];
}

it('renders the site page for every role', function (string $role): void {
    [$site] = seedSites();

    $this->actingAs(User::factory()->role($role)->create())
        ->get('/sites/'.$site->id)
        ->assertOk()
        ->assertSee('Example Clinic')
        ->assertSee('Example Clinic Network')
        ->assertSee('reporting')
        ->assertSee('rmarlowe');
})->with(['operator', 'reviewer', 'auditor']);

it('shows every section for one site with seeded rows', function (): void {
    [$site] = seedSites();
    $this->actingAs(User::factory()->create());

    Livewire::test(SitePage::class, ['site' => $site])
        ->assertViewHas('sessions', fn ($p): bool => $p->total() === 1 && $p->first()->user_login === 'rmarlowe')
        ->assertViewHas('topPeople', fn ($rows): bool => $rows->count() === 1 && (int) $rows[0]->logins_count === 2 && (int) $rows[0]->distinct_ips === 2)
        ->assertViewHas('multipleIps', fn ($g): bool => $g->count() === 1)
        ->assertViewHas('failedTotal', 1)
        ->assertViewHas('failedByUsername', fn ($rows): bool => $rows->pluck('username')->all() === ['admin'])
        ->assertViewHas('failedByIp', fn ($rows): bool => $rows->count() === 1 && $rows[0]->ip === '203.0.113.66')
        ->assertViewHas('accountCounts', fn ($c): bool => $c['never'] === 0 && $c['admins'] === 0)
        ->assertViewHas('recent', fn ($events): bool => $events->count() === 4)
        ->assertSee('Seen from residential and campus at once.')
        ->assertSee('/accounts?scope=site%3A'.$site->id.'&amp;list=admins', false)
        ->assertSee(route('person', Account::where('user_login', 'rmarlowe')->value('identity_id')));
});

it('returns 404 for an unknown site', function (): void {
    seedSites();
    $user = User::factory()->create();

    $this->actingAs($user)->get('/sites/999999')->assertNotFound();
    $this->actingAs($user)->get('/sites/not-a-number')->assertNotFound();
});

it('shows reviewers a hash instead of a raw IP older than 30 days', function (): void {
    [$site] = seedSites();

    $this->actingAs(User::factory()->role(User::OPERATOR)->create());
    Livewire::test(SitePage::class, ['site' => $site])->assertSee('203.0.113.50');

    foreach ([User::REVIEWER, User::AUDITOR] as $role) {
        $this->actingAs(User::factory()->role($role)->create());
        Livewire::test(SitePage::class, ['site' => $site])
            ->assertDontSee('203.0.113.50')
            ->assertSee('hash ')
            ->assertSee('198.51.100.7');
    }
});

it('accepts only 7, 30, or 90 days for the login period', function (): void {
    [$site] = seedSites();
    $this->actingAs(User::factory()->create());

    $page = Livewire::test(SitePage::class, ['site' => $site])
        ->assertSet('days', 30)
        ->call('setDays', 90)
        ->assertSet('days', 90)
        ->assertViewHas('topPeople', fn ($rows): bool => (int) $rows[0]->logins_count === 3)
        ->call('setDays', 30)
        ->assertSet('days', 30)
        ->call('setDays', 90)
        ->call('setDays', 45)
        ->assertSet('days', 90)
        ->call('setDays', -1)
        ->assertSet('days', 90)
        ->call('setDays', 7)
        ->assertSet('days', 7);

    expect(fn () => $page->set('days', 45))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $page->set('site', Site::query()->latest('id')->first()))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('counts each of the four account lists in the summary', function (): void {
    [$site] = seedSites();
    $this->actingAs(User::factory()->create());

    Livewire::test(SitePage::class, ['site' => $site])
        ->assertViewHas('accountCounts', fn ($counts): bool => $counts->keys()->all() === ['admins', 'stale120', 'never', 'app_passwords']);
});

it('shows only that site, not other sites of the install or other installs', function (): void {
    [$site, $pharmacy] = seedSites();
    $this->actingAs(User::factory()->create());

    Livewire::test(SitePage::class, ['site' => $site])
        ->assertSee('rmarlowe')
        ->assertDontSee('jvance')
        ->assertDontSee('tokafor')
        ->assertDontSee('pharmacybot')
        ->assertDontSee('203.0.113.77')
        ->assertDontSee('Pharmacy Hours Notice')
        ->assertDontSee('Pharmacy-only person seen twice.');

    Livewire::test(SitePage::class, ['site' => $pharmacy])
        ->assertSee('jvance')
        ->assertSee('pharmacybot')
        ->assertSee('Pharmacy Hours Notice')
        ->assertSee('Pharmacy-only person seen twice.')
        ->assertDontSee('tokafor')
        ->assertDontSee('Seen from residential and campus at once.')
        ->assertViewHas('sessions', fn ($p): bool => $p->total() === 1 && $p->first()->user_login === 'jvance');
});

it('audits the site page view', function (): void {
    [$site] = seedSites();
    $user = User::factory()->create();

    $this->actingAs($user)->get('/sites/'.$site->id)->assertOk();

    expect(DashboardAudit::where('action', 'view')->where('target', '/sites/'.$site->id)->where('user_id', $user->id)->exists())->toBeTrue();
});

it('links site names from Site health and Most logins by site', function (): void {
    [$site, $pharmacy, $other] = seedSites();
    $otherSite = Site::where('install_id', $other->id)->firstOrFail();
    $this->actingAs(User::factory()->create());

    Livewire::test(SiteHealth::class)
        ->assertSee(route('site', $site->id))
        ->assertSee(route('site', $pharmacy->id))
        ->assertSee(route('site', $otherSite->id));

    Livewire::test(MostLogins::class)
        ->call('setBy', 'site')
        ->assertSee(route('site', $site->id))
        ->assertSee(route('site', $otherSite->id));
});

it('keeps other query parameters when a link sets the site picker', function (): void {
    [$site] = seedSites();
    $this->actingAs(User::factory()->create());

    $this->get('/accounts?scope=site:'.$site->id.'&list=never')->assertRedirect('/accounts?list=never');
    expect(session('rollcall.scope'))->toBe('site:'.$site->id);
});

it('links a site to its web address', function (): void {
    [$site] = seedSites();
    $this->actingAs(User::factory()->create());

    Livewire::test(SitePage::class, ['site' => $site])
        ->assertSeeHtml('<a href="https://clinic.example.org/" rel="noopener noreferrer">');
});

it('never links a stored site address that is not a web address', function (): void {
    [$site] = seedSites();
    // As a row stored before the hub checked the address.
    DB::table('sites')->where('id', $site->id)->update(['url' => 'javascript:alert(1)', 'name' => null]);
    $this->actingAs(User::factory()->create());

    Livewire::test(SitePage::class, ['site' => $site->fresh()])
        ->assertSee('blog '.$site->blog_id)
        ->assertDontSee('javascript:alert');
});
