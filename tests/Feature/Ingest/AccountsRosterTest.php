<?php

use App\Models\Account;
use App\Models\Identity;
use Illuminate\Support\Str;

function rosterRow(array $overrides = []): array
{
    return array_replace([
        'user_id' => 12,
        'user_login' => 'rmarlowe',
        'display_name' => 'Rae Marlowe',
        'user_email_hash' => hash_hmac('sha256', 'rmarlowe@example.org', 'test-email-salt-0123456789abcdef0123'),
        'registered_at' => '2021-03-04T10:00:00.000000Z',
        'last_login_at' => now()->subDays(3)->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'roles_by_blog' => ['1' => ['editor']],
        'is_super_admin' => false,
        'unfiltered_html_blogs' => [1],
        'app_passwords' => ['count' => 2, 'last_used_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ], $overrides);
}

function rosterBody(int $sequence, array $accounts, string $id, int $page = 1, int $pages = 1, ?string $takenAt = null): array
{
    return envelope($sequence, [
        'roster' => ['id' => $id, 'taken_at' => $takenAt ?? now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'page' => $page, 'pages' => $pages],
        'accounts' => $accounts,
    ]);
}

it('stores roster fields on the account and names the person', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/accounts', $install, $key, rosterBody(1, [rosterRow()], (string) Str::uuid()))
        ->assertStatus(202)
        ->assertJson(['status' => 'accepted', 'accepted' => 1]);

    $account = Account::firstOrFail();
    expect($account->display_name)->toBe('Rae Marlowe')
        ->and($account->registered_at->year)->toBe(2021)
        ->and($account->app_password_count)->toBe(2)
        ->and($account->unfiltered_html_blogs)->toBe([1])
        ->and($account->rolesFor(1))->toBe(['editor'])
        ->and($account->last_login_at)->not->toBeNull()
        ->and($account->identity->display_name)->toBe('Rae Marlowe');
});

it('marks accounts missing from a complete roster as deleted', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/accounts', $install, $key, rosterBody(1, [rosterRow(), rosterRow(['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null])], (string) Str::uuid(), takenAt: now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);

    $id = (string) Str::uuid();
    signedPost('/api/v1/accounts', $install, $key, rosterBody(2, [rosterRow()], $id, 1, 2))->assertStatus(202);
    expect(Account::whereNotNull('deleted_in_wp_at')->count())->toBe(0);

    signedPost('/api/v1/accounts', $install, $key, rosterBody(3, [], $id, 2, 2))->assertStatus(202);
    expect(Account::where('wp_user_id', 13)->value('deleted_in_wp_at'))->not->toBeNull()
        ->and(Account::where('wp_user_id', 12)->value('deleted_in_wp_at'))->toBeNull()
        ->and($install->fresh()->last_roster_id)->toBe($id);
});

it('never deletes from a roster with a missing page', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/accounts', $install, $key, rosterBody(1, [rosterRow(), rosterRow(['user_id' => 13, 'user_login' => 'tokafor'])], (string) Str::uuid(), takenAt: now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);

    signedPost('/api/v1/accounts', $install, $key, rosterBody(2, [rosterRow()], (string) Str::uuid(), 1, 3))->assertStatus(202);

    expect(Account::whereNotNull('deleted_in_wp_at')->count())->toBe(0);
});

it('does not let an older roster finishing late undo a newer one', function (): void {
    [$install, $key] = makeInstall();
    $new = (string) Str::uuid();
    $old = (string) Str::uuid();
    $both = [rosterRow(), rosterRow(['user_id' => 13, 'user_login' => 'tokafor'])];

    signedPost('/api/v1/accounts', $install, $key, rosterBody(1, $both, (string) Str::uuid(), takenAt: now()->subHours(3)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/accounts', $install, $key, rosterBody(2, $both, $new))->assertStatus(202);
    // Older snapshot (taken an hour ago) that lacks user 13 arrives last.
    signedPost('/api/v1/accounts', $install, $key, rosterBody(3, [rosterRow()], $old, takenAt: now()->subHour()->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);

    expect(Account::where('wp_user_id', 13)->value('deleted_in_wp_at'))->toBeNull();
});

it('leaves alone accounts the hub first saw after the snapshot', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['user_id' => 44, 'user_login' => 'newhire', 'user_email_hash' => null])]]))->assertStatus(202);

    signedPost('/api/v1/accounts', $install, $key, rosterBody(1, [rosterRow()], (string) Str::uuid(), takenAt: now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);

    expect(Account::where('wp_user_id', 44)->value('deleted_in_wp_at'))->toBeNull();
});

it('keeps the newer last login when the roster is behind the events', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);
    $fromEvent = Account::firstOrFail()->last_login_at;

    signedPost('/api/v1/accounts', $install, $key, rosterBody(1, [rosterRow(['last_login_at' => '2020-01-01T00:00:00.000000Z'])], (string) Str::uuid()))->assertStatus(202);

    expect(Account::firstOrFail()->last_login_at->equalTo($fromEvent))->toBeTrue();
});

it('rejects a roster page with unknown keys or a bad page number', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/accounts', $install, $key, rosterBody(1, [rosterRow(['user_pass' => 'x'])], (string) Str::uuid(), 3, 2))->assertStatus(422);

    expect($response->json('fields'))->toContain('accounts.0', 'roster.page')
        ->and($response->getContent())->not->toContain('rmarlowe');
    expect(Identity::count())->toBe(0);
});
