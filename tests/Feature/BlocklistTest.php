<?php

use App\Livewire\Alerts;
use App\Livewire\BlocklistPage;
use App\Livewire\FailedLogins;
use App\Models\BlockedAddress;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\KnownNetwork;
use App\Models\Signal;
use App\Models\User;
use App\Services\Blocklist;
use App\Services\IpClassifier;
use Livewire\Livewire;

function health(int $seq, ?string $version = null): array
{
    return envelope($seq, [
        'wp_version' => '6.8.2', 'php_version' => '8.2.12', 'multisite' => false, 'queue_depth' => 0,
        'oldest_queued_at' => null, 'last_ship_at' => null, 'last_error' => null, 'sites' => [],
        'blocklist_version' => $version,
    ]);
}

it('refuses unsafe entries and accepts reasonable ones', function (string $cidr, bool $ok): void {
    KnownNetwork::create(['cidr' => '192.0.2.0/25', 'label' => 'Example campus', 'ip_class' => 'uams']);

    expect(app(Blocklist::class)->refusal($cidr) === null)->toBe($ok);
})->with([
    'single address' => ['203.0.113.7', true],
    'a /24' => ['203.0.113.0/24', true],
    'ipv6 /64' => ['2001:db8:1:2::/64', true],
    'too wide' => ['203.0.112.0/23', false],
    'ipv6 too wide' => ['2001:db8::/48', false],
    'private' => ['10.1.2.3', false],
    'loopback' => ['127.0.0.1', false],
    'campus address' => ['192.0.2.10', false],
    'range covering campus' => ['192.0.2.0/24', false],
    'garbage' => ['not an address', false],
]);

it('lets operators add and remove entries, and audits both', function (): void {
    $operator = User::factory()->create();
    $this->actingAs($operator);

    Livewire::test(BlocklistPage::class)
        ->set('cidr', '10.0.0.1')->set('reason', 'test')->call('add')->assertHasErrors('cidr')
        ->set('cidr', '203.0.113.7')->set('days', 30)->set('reason', 'Password guessing')->call('add')->assertHasNoErrors()
        ->assertSee('203.0.113.7');

    $entry = BlockedAddress::firstOrFail();
    expect((int) round(now()->diffInDays($entry->expires_at)))->toBe(30)
        ->and($entry->created_by)->toBe($operator->id);

    Livewire::test(BlocklistPage::class)->call('remove', $entry->id)->assertSee('No active entries');
    expect($entry->fresh()->removed_at)->not->toBeNull()
        ->and(DashboardAudit::whereIn('action', ['block_add', 'block_remove'])->count())->toBe(2);
});

it('does not let reviewers or auditors change the list', function (string $role): void {
    $this->actingAs(User::factory()->role($role)->create());

    Livewire::test(BlocklistPage::class)->assertDontSee('Password guessing against')
        ->set('cidr', '203.0.113.7')->set('reason', 'x')->call('add')->assertForbidden();
    expect(BlockedAddress::count())->toBe(0);
})->with(['reviewer', 'auditor']);

it('sends active entries for the install in the health response and records the version the agent reports', function (): void {
    [$install, $key] = makeInstall();
    [$other] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);
    $op = User::factory()->create();
    $b = app(Blocklist::class);
    $b->add('203.0.113.7', 7, 'everywhere', $op);
    $b->add('203.0.113.8', 7, 'this install only', $op, $install->id);
    $b->add('203.0.113.9', 7, 'other install only', $op, $other->id);
    $b->remove($b->add('203.0.113.10', 7, 'removed', $op), $op);
    BlockedAddress::create(['cidr' => '203.0.113.11', 'reason' => 'expired', 'created_at' => now()->subDays(8), 'expires_at' => now()->subDay()]);

    $response = signedPost('/api/v1/health', $install, $key, health(1))->assertStatus(202);
    $list = $response->json('config.blocklist');

    expect(collect($list['entries'])->pluck('cidr')->all())->toBe(['203.0.113.7', '203.0.113.8'])
        ->and($list['version'])->toHaveLength(64);

    signedPost('/api/v1/health', $install, $key, health(2, $list['version']))->assertStatus(202);
    expect($install->fresh()->blocklist_version)->toBe($list['version']);

    $this->actingAs($op);
    Livewire::test(BlocklistPage::class)->assertSee('current');
});

it('blocks a failed-login source in one click, and refuses campus addresses', function (): void {
    KnownNetwork::create(['cidr' => '192.0.2.0/25', 'label' => 'Example campus', 'ip_class' => 'uams']);
    app(IpClassifier::class)->forget();
    [$install, $key] = makeInstall();
    $fail = fn (string $ip): array => sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => $ip, 'meta' => ['username' => 'admin', 'username_exists' => false]]);
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [$fail('203.0.113.66'), $fail('192.0.2.20')]]))->assertStatus(202);
    $this->actingAs(User::factory()->create());

    $hash = fn (string $ip) => app(IpClassifier::class)->hash($ip);
    Livewire::test(FailedLogins::class)->call('block', $hash('203.0.113.66'))->assertSee('Blocked 203.0.113.66 for 7 days');
    Livewire::test(FailedLogins::class)->call('block', $hash('192.0.2.20'))->assertSee('could lock out a whole office');

    expect(BlockedAddress::pluck('cidr')->all())->toBe(['203.0.113.66']);

    $this->actingAs(User::factory()->role(User::REVIEWER)->create());
    Livewire::test(FailedLogins::class)->assertDontSee('Block 7 days')->call('block', $hash('203.0.113.66'))->assertForbidden();
});

it('blocks the source of a failed-login burst alert', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['event' => 'login.failed', 'user_id' => null, 'user_email_hash' => null, 'roles' => [], 'ip' => '203.0.113.99'])]]))->assertStatus(202);
    $signal = Signal::create([
        'install_id' => $install->id, 'kind' => 'failed_login_burst', 'weight' => 5, 'fingerprint' => 'test-burst',
        'evidence' => '60 failed logins in 10 minutes.', 'context' => ['first_event' => Event::first()->id],
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    $this->actingAs(User::factory()->create());

    Livewire::test(Alerts::class)->assertSee('Block this address')->call('blockSource', $signal->id)->assertSee('Blocked 203.0.113.99');
    expect(BlockedAddress::value('cidr'))->toBe('203.0.113.99');
});
