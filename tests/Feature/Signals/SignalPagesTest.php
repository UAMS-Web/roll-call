<?php

use App\Jobs\SendDigest;
use App\Livewire\Alerts;
use App\Livewire\KnownNetworks;
use App\Livewire\MultipleIps;
use App\Livewire\PersonPage;
use App\Livewire\Reports;
use App\Mail\DigestMail;
use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\KnownNetwork;
use App\Models\Signal;
use App\Models\User;
use App\Services\IdentityMerger;
use App\Services\IpClassifier;
use App\Support\ExportSigner;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;

function signalFor(Identity $identity, string $kind = 'privilege_escalation', int $weight = 6, array $extra = []): Signal
{
    return Signal::create($extra + [
        'identity_id' => $identity->id,
        'kind' => $kind,
        'weight' => $weight,
        'fingerprint' => 'test:'.$kind.':'.$identity->id.':'.Str::random(6),
        'evidence' => 'Test evidence for '.$kind.'.',
        'first_seen_at' => now()->subHour(),
        'last_seen_at' => now()->subMinutes(10),
    ]);
}

it('lists open alerts and lets operators acknowledge, snooze, and copy a ticket', function (): void {
    $person = Identity::create(['display_name' => 'Rae Marlowe']);
    $signal = signalFor($person);
    signalFor($person, 'off_hours', 1);
    $operator = User::factory()->create();
    $this->actingAs($operator);

    Livewire::test(Alerts::class)
        ->assertSee('Privilege escalation')
        ->assertDontSee('Off-hours login')
        ->call('ticket', $signal->id)
        ->assertSee('## Roll Call: Privilege escalation')
        ->set('ackNote', 'Approved change, ticket 123.')
        ->call('acknowledge', $signal->id)
        ->assertDontSee('Test evidence for privilege_escalation');

    expect($signal->fresh()->acknowledged_by)->toBe($operator->id)
        ->and($signal->fresh()->acknowledged_note)->toBe('Approved change, ticket 123.')
        ->and(DashboardAudit::where('action', 'signal_ack')->exists())->toBeTrue();

    $other = signalFor($person, 'platform_change', 5);
    Livewire::test(Alerts::class)->call('snooze', $other->id, 7)->assertDontSee('Test evidence for platform_change');
    Livewire::test(Alerts::class)->set('show', 'snoozed')->assertSee('Test evidence for platform_change');
});

it('does not let reviewers or auditors acknowledge', function (string $role): void {
    $signal = signalFor(Identity::create(['display_name' => 'Rae Marlowe']));
    $this->actingAs(User::factory()->role($role)->create());

    Livewire::test(Alerts::class)->assertDontSee('Snooze 1 day')->call('acknowledge', $signal->id)->assertForbidden();
    expect($signal->fresh()->acknowledged_at)->toBeNull();
})->with(['reviewer', 'auditor']);

it('shows the alert count in the top bar and people with multiple IPs', function (): void {
    $person = Identity::create(['display_name' => 'Web Team (shared)']);
    signalFor($person, 'concurrent_ips', 6);
    $this->actingAs(User::factory()->create());

    $this->get('/')->assertOk()->assertSeeInOrder(['1', 'alerts open']);
    Livewire::test(MultipleIps::class)->assertSee('Web Team (shared)')->assertSee('score 6');
});

it('lets operators manage known networks and checks the range', function (): void {
    $this->actingAs(User::factory()->create());

    Livewire::test(KnownNetworks::class)
        ->set('cidr', '999.1.1.0/24')->set('label', 'Bad')->call('add')->assertHasErrors('cidr')
        ->set('cidr', '198.51.100.0/24')->set('label', 'Example VPN egress')->set('ipClass', 'uams')->call('add')->assertHasNoErrors();

    expect(KnownNetwork::where('cidr', '198.51.100.0/24')->exists())->toBeTrue()
        ->and(app(IpClassifier::class)->classify('198.51.100.9'))->toBe('uams');

    Livewire::test(KnownNetworks::class)->call('remove', KnownNetwork::first()->id);
    expect(KnownNetwork::count())->toBe(0)->and(DashboardAudit::where('action', 'network_remove')->exists())->toBeTrue();

    $this->actingAs(User::factory()->role(User::REVIEWER)->create());
    Livewire::test(KnownNetworks::class)->set('cidr', '192.0.2.0/24')->set('label', 'x')->call('add')->assertForbidden();
});

it('exports events as CSV with batch hashes and a signed PDF summary', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['occurred_at' => now()->subDays(40)->utc()->format('Y-m-d\TH:i:s.u\Z')]),
        sampleEvent(['event' => 'post.published', 'object_type' => 'post', 'object_label' => '=cmd|calc']),
    ]]))->assertStatus(202);
    $from = now()->setTimezone('America/Chicago')->subDays(60)->format('Y-m-d');
    $to = now()->setTimezone('America/Chicago')->format('Y-m-d');
    $batch = Batch::first();

    $reviewer = User::factory()->role(User::REVIEWER)->create();
    $csv = $this->actingAs($reviewer)->get("/reports/export?format=csv&from={$from}&to={$to}")->assertOk();
    $body = $csv->getContent();
    expect($body)->toContain($batch->body_hash)
        ->toContain("'=cmd|calc")
        // A reviewer's export carries no raw IP, not even for the row recorded today.
        ->and(substr_count($body, '198.51.100.7'))->toBe(0)
        ->and($csv->headers->get('X-RollCall-CSV-SHA256'))->toBe(hash('sha256', $body));

    $pdf = $this->get("/reports/export?format=pdf&from={$from}&to={$to}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF')
        ->and(DashboardAudit::where('action', 'export')->count())->toBe(2);

    $operatorCsv = $this->actingAs(User::factory()->create())->get("/reports/export?format=csv&from={$from}&to={$to}")->assertOk()->getContent();
    expect(substr_count($operatorCsv, '198.51.100.7'))->toBe(2);

    $this->actingAs(User::factory()->role(User::AUDITOR)->create())->get("/reports/export?format=csv&from={$from}&to={$to}")->assertForbidden();
});

it('verifies a signed manifest and rejects a changed one', function (): void {
    $manifest = '{"rows":2,"csv_sha256":"abc"}';
    $signature = ExportSigner::sign($manifest);

    $this->artisan('rollcall:verify-export', ['manifest' => $manifest, 'signature' => $signature])->assertSuccessful();
    $this->artisan('rollcall:verify-export', ['manifest' => str_replace('2', '3', $manifest), 'signature' => $signature])->assertFailed();
});

it('previews and sends the digests', function (): void {
    Mail::fake();
    signalFor(Identity::create(['display_name' => 'Rae Marlowe']));
    $this->actingAs(User::factory()->role(User::AUDITOR)->create());

    Livewire::test(Reports::class)->set('tab', 'daily')->assertSee('Roll Call daily digest');
    Livewire::test(Reports::class)->set('tab', 'weekly')->assertSee('Roll Call weekly digest');

    new SendDigest('daily')->handle();
    Mail::assertSent(DigestMail::class, fn (DigestMail $m): bool => $m->hasTo('alerts@example.org') && $m->digest['type'] === 'daily');
});

it('moves signals with a merge and lets operators mark Web Services', function (): void {
    $keep = Identity::create(['display_name' => 'Rae Marlowe']);
    $gone = Identity::create(['display_name' => 'R. Marlowe']);
    $signal = signalFor($gone);
    $operator = User::factory()->create();

    app(IdentityMerger::class)->merge($keep, $gone, $operator);
    expect($signal->fresh()->identity_id)->toBe($keep->id);

    $this->actingAs($operator);
    Livewire::test(PersonPage::class, ['identity' => $keep])->call('toggleWebServices')->assertSee('Web Services');
    expect($keep->fresh()->is_web_services)->toBeTrue();
});
