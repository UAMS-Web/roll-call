<?php

use App\Livewire\PersonPage;
use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Identity;
use App\Models\IdentityNote;
use App\Models\User;
use App\Services\IdentityMerger;
use Livewire\Livewire;

function hashFor(string $email): string
{
    return hash_hmac('sha256', $email, 'test-email-salt-0123456789abcdef0123');
}

/**
 * Two installs, one person with two different addresses: two identities until an operator merges them.
 *
 * @return array{0: Identity, 1: Identity}
 */
function twoIdentities(): array
{
    [$a, $keyA] = makeInstall();
    [$b, $keyB] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);
    signedPost('/api/v1/events', $a, $keyA, envelope(1, ['events' => [sampleEvent(['user_id' => 5, 'user_email_hash' => hashFor('rae@example.org')])]]))->assertStatus(202);
    signedPost('/api/v1/events', $b, $keyB, envelope(1, ['events' => [sampleEvent(['user_id' => 8, 'user_login' => 'rmarlowe2', 'user_email_hash' => hashFor('rae.marlowe@example.org')])]]))->assertStatus(202);

    return [Account::where('wp_user_id', 5)->firstOrFail()->identity, Account::where('wp_user_id', 8)->firstOrFail()->identity];
}

it('merges one person into another without touching events', function (): void {
    [$keep, $gone] = twoIdentities();
    IdentityNote::create(['identity_id' => $gone->id, 'body' => 'Checked with the department.', 'created_at' => now()]);
    $eventsBefore = Event::orderBy('id')->get(['id', 'account_id'])->toArray();
    $operator = User::factory()->create();

    $this->actingAs($operator);
    Livewire::test(PersonPage::class, ['identity' => $keep])->call('merge', $gone->id)->assertSee('Merged');

    expect(Identity::find($gone->id))->toBeNull()
        ->and(Account::where('identity_id', $keep->id)->count())->toBe(2)
        ->and($keep->emailHashes()->count())->toBe(2)
        ->and(IdentityNote::where('identity_id', $keep->id)->count())->toBe(1)
        ->and(Event::orderBy('id')->get(['id', 'account_id'])->toArray())->toBe($eventsBefore)
        ->and(DashboardAudit::where('action', 'identity_merge')->where('user_id', $operator->id)->exists())->toBeTrue();
});

it('sends a new account with a merged address to the merged person', function (): void {
    [$keep, $gone] = twoIdentities();
    app(IdentityMerger::class)->merge($keep, $gone, User::factory()->create());

    [$c, $keyC] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    signedPost('/api/v1/events', $c, $keyC, envelope(1, ['events' => [sampleEvent(['user_id' => 3, 'user_email_hash' => hashFor('rae.marlowe@example.org')])]]))->assertStatus(202);

    expect(Account::where('install_id', $c->id)->value('identity_id'))->toBe($keep->id)
        ->and(Identity::count())->toBe(1);
});

it('splits an account off into a new person who stays split', function (): void {
    [$keep, $gone] = twoIdentities();
    $merger = app(IdentityMerger::class);
    $merger->merge($keep, $gone, User::factory()->create());

    $account = Account::where('wp_user_id', 8)->firstOrFail();

    $this->actingAs(User::factory()->create());
    Livewire::test(PersonPage::class, ['identity' => $keep])->call('split', $account->id)->assertRedirect();

    $account->refresh();
    expect($account->identity_id)->not->toBe($keep->id)
        ->and($account->identity_locked)->toBeTrue()
        ->and(DashboardAudit::where('action', 'identity_split')->exists())->toBeTrue();

    // The next event for that account does not pull it back.
    $install = $account->install;
    [, $key] = [null, $install->key];
    signedPost('/api/v1/events', $install, $key, envelope(2, ['events' => [sampleEvent(['user_id' => 8, 'user_login' => 'rmarlowe2', 'user_email_hash' => hashFor('rae.marlowe@example.org')])]]))->assertStatus(202);
    expect($account->fresh()->identity_id)->not->toBe($keep->id);
});

it('refuses to split the only account a person has', function (): void {
    [$keep] = twoIdentities();
    $this->actingAs(User::factory()->create());

    Livewire::test(PersonPage::class, ['identity' => $keep])
        ->call('split', Account::where('identity_id', $keep->id)->value('id'))
        ->assertSee('the only one');
});

it('lets only operators merge and split', function (string $role): void {
    [$keep, $gone] = twoIdentities();
    $this->actingAs(User::factory()->role($role)->create());

    Livewire::test(PersonPage::class, ['identity' => $keep])->call('merge', $gone->id)->assertForbidden();
    expect(Identity::find($gone->id))->not->toBeNull();
})->with(['reviewer', 'auditor']);

it('lets operators and reviewers add notes, not auditors', function (): void {
    [$keep] = twoIdentities();

    $this->actingAs(User::factory()->role(User::REVIEWER)->create());
    Livewire::test(PersonPage::class, ['identity' => $keep])->set('note', 'Shared desk account, confirmed.')->call('addNote')->assertSee('Shared desk account, confirmed.');

    $this->actingAs(User::factory()->role(User::AUDITOR)->create());
    Livewire::test(PersonPage::class, ['identity' => $keep])->set('note', 'Should not save')->call('addNote')->assertForbidden();

    expect(IdentityNote::count())->toBe(1);
});

it('shows accounts, sessions, and the unified timeline on the person page', function (): void {
    [$keep, $gone] = twoIdentities();
    app(IdentityMerger::class)->merge($keep, $gone, User::factory()->create());

    $this->actingAs(User::factory()->role(User::AUDITOR)->create())
        ->get(route('person', $keep))
        ->assertOk()
        ->assertSee('Example Clinic Network')
        ->assertSee('Example Research Portal')
        ->assertSee('rmarlowe2')
        ->assertDontSee('Merge another person');
});
