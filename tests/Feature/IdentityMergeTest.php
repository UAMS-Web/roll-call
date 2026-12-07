<?php

use App\Livewire\PersonPage;
use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Identity;
use App\Models\IdentityNote;
use App\Models\Install;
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

/**
 * Sends one event for a WordPress user of an install, with an address or none.
 */
function eventFrom(Install $install, int $sequence, int $user, ?string $email): void
{
    signedPost('/api/v1/events', $install, $install->key, envelope($sequence, ['events' => [sampleEvent([
        'user_id' => $user, 'user_email_hash' => $email === null ? null : hashFor($email),
    ])]]))->assertStatus(202);
}

function accountOf(int $user): Account
{
    return Account::query()->where('wp_user_id', $user)->sole();
}

it('keeps an account with its person when it takes another person’s address', function (): void {
    [$mine, $theirs] = twoIdentities();
    $install = accountOf(5)->install;

    eventFrom($install, 2, 5, 'rae.marlowe@example.org');

    expect(accountOf(5)->only(['identity_id', 'email_hash']))->toBe(['identity_id' => $mine->id, 'email_hash' => hashFor('rae.marlowe@example.org')])
        ->and($theirs->emailHashes()->pluck('email_hash')->all())->toBe([hashFor('rae.marlowe@example.org')])
        ->and(Identity::count())->toBe(2);
});

it('does not claim a changed address for the account’s person', function (bool $locked): void {
    [$mine] = twoIdentities();
    accountOf(5)->forceFill(['identity_locked' => $locked])->save();

    eventFrom(accountOf(5)->install, 2, 5, 'next.hire@example.org');
    [$other, $key] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    eventFrom($other, 1, 3, 'next.hire@example.org');

    expect(accountOf(5)->identity_id)->toBe($mine->id)
        ->and(accountOf(3)->identity_id)->not->toBe($mine->id)
        ->and($mine->emailHashes()->pluck('email_hash')->all())->toBe([hashFor('rae@example.org')]);
})->with(['linked by its address' => false, 'moved by an operator' => true]);

it('links an account by the first address it reports', function (): void {
    [, $theirs] = twoIdentities();
    [$install] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    eventFrom($install, 1, 3, null);
    $placeholder = accountOf(3)->identity_id;

    eventFrom($install, 2, 3, 'rae.marlowe@example.org');

    expect(accountOf(3)->identity_id)->toBe($theirs->id)->not->toBe($placeholder);
});

it('claims the first address of an account an operator moved before it had one', function (): void {
    [$mine] = twoIdentities();
    [$install] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    eventFrom($install, 1, 3, null);
    accountOf(3)->forceFill(['identity_id' => $mine->id, 'identity_locked' => true])->save();

    eventFrom($install, 2, 3, 'next.hire@example.org');

    expect(accountOf(3)->identity_id)->toBe($mine->id)
        ->and($mine->emailHashes()->pluck('email_hash')->all())->toContain(hashFor('next.hire@example.org'));
});

it('links an account that lost its person by the address it now reports', function (): void {
    [, $theirs] = twoIdentities();
    $install = accountOf(5)->install;
    accountOf(5)->forceFill(['identity_id' => null])->save();

    eventFrom($install, 2, 5, 'rae.marlowe@example.org');

    expect(accountOf(5)->identity_id)->toBe($theirs->id);
});

it('leaves another person’s address with them when an account linked by it is split from somebody else', function (): void {
    [$mine, $theirs] = twoIdentities();
    [$install] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    eventFrom($install, 1, 3, 'rae.marlowe@example.org');
    accountOf(8)->forceFill(['identity_id' => null])->save();
    accountOf(3)->forceFill(['identity_id' => $mine->id])->save();

    $new = app(IdentityMerger::class)->split(accountOf(3), User::factory()->create());

    expect($theirs->emailHashes()->count())->toBe(1)
        ->and($new->emailHashes()->count())->toBe(0);
});

it('keeps an address with a person who has another account reporting it now', function (): void {
    [$mine] = twoIdentities();
    [$install] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    eventFrom($install, 1, 3, 'rae@example.org');
    // Another account of this person, linked by an older address, that now reports the same one.
    accountOf(5)->forceFill(['linked_email_hash' => hashFor('rae.old@example.org')])->save();

    $new = app(IdentityMerger::class)->split(accountOf(3), User::factory()->create());

    expect($mine->emailHashes()->count())->toBe(1)
        ->and($new->emailHashes()->count())->toBe(0);
});

it('splits off the address that linked an account, not the one it reports now', function (): void {
    [$mine] = twoIdentities();
    [$install] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    eventFrom($install, 1, 3, 'rae@example.org');
    eventFrom($install, 2, 3, 'next.hire@example.org');
    // The account that shared the address is gone, so only the split account was linked by it.
    accountOf(5)->forceFill(['identity_id' => null])->save();
    [$other] = makeInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    eventFrom($other, 1, 4, null);
    accountOf(4)->forceFill(['identity_id' => $mine->id])->save();

    $new = app(IdentityMerger::class)->split(accountOf(3), User::factory()->create());

    expect($new->emailHashes()->pluck('email_hash')->all())->toBe([hashFor('rae@example.org')])
        ->and($mine->emailHashes()->count())->toBe(0);
});

it('keeps an address with a person whose own account was linked by it and has since changed', function (): void {
    [$mine] = twoIdentities();
    [$install] = makeInstall(['name' => 'Example Nursing School', 'url' => 'https://nursing.example.org']);
    // An account moved here before this change: linked by the address it still reports.
    eventFrom($install, 1, 3, 'rae@example.org');
    eventFrom(accountOf(5)->install, 2, 5, 'rae.renamed@example.org');

    $new = app(IdentityMerger::class)->split(accountOf(3), User::factory()->create());

    expect($mine->emailHashes()->pluck('email_hash')->all())->toBe([hashFor('rae@example.org')])
        ->and($new->emailHashes()->count())->toBe(0);
});

it('records the first address of an account and keeps it through later changes', function (): void {
    twoIdentities();
    eventFrom(accountOf(5)->install, 2, 5, 'next.hire@example.org');

    expect(accountOf(5)->only(['linked_email_hash', 'email_hash']))->toBe([
        'linked_email_hash' => hashFor('rae@example.org'), 'email_hash' => hashFor('next.hire@example.org'),
    ]);
});
