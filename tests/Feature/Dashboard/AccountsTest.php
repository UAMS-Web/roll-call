<?php

use App\Livewire\Accounts;
use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\Install;
use App\Models\User;
use Livewire\Livewire;

function acct(Install $install, int $wpId, array $attrs = []): Account
{
    $identity = Identity::create(['display_name' => $attrs['display_name'] ?? 'Person '.$wpId]);

    return Account::create($attrs + [
        'install_id' => $install->id,
        'wp_user_id' => $wpId,
        'identity_id' => $identity->id,
        'user_login' => 'user'.$wpId,
        'roles_by_blog' => [1 => ['editor']],
        'first_seen_at' => now(),
    ]);
}

function estateForAccounts(): Install
{
    [$install] = makeInstall();
    acct($install, 1, ['user_login' => 'nevers', 'last_login_at' => null]);
    acct($install, 2, ['user_login' => 'stale150', 'last_login_at' => now()->subDays(150)]);
    acct($install, 3, ['user_login' => 'stale200', 'last_login_at' => now()->subDays(200)]);
    acct($install, 4, ['user_login' => 'theadmin', 'last_login_at' => now(), 'roles_by_blog' => [1 => ['administrator']], 'unfiltered_html_blogs' => [1]]);
    acct($install, 5, ['user_login' => 'richeditor', 'last_login_at' => now(), 'unfiltered_html_blogs' => [1]]);
    acct($install, 6, ['user_login' => 'apiuser', 'last_login_at' => now(), 'app_password_count' => 1]);
    acct($install, 7, ['user_login' => 'bigboss', 'last_login_at' => now(), 'is_super_admin' => true]);
    acct($install, 8, ['user_login' => 'goneuser', 'last_login_at' => null, 'deleted_in_wp_at' => now()]);

    return $install;
}

function listed(string $list): array
{
    return Livewire::test(Accounts::class)->call('show', $list)->viewData('accounts')->pluck('user_login')->sort()->values()->all();
}

it('builds each account list and leaves out deleted accounts', function (): void {
    estateForAccounts();
    $this->actingAs(User::factory()->create());

    expect(listed('never'))->toBe(['nevers'])
        ->and(listed('stale120'))->toBe(['stale150', 'stale200'])
        ->and(listed('stale180'))->toBe(['stale200'])
        ->and(listed('admins'))->toBe(['theadmin'])
        ->and(listed('unfiltered'))->toBe(['richeditor'])
        ->and(listed('app_passwords'))->toBe(['apiuser'])
        ->and(listed('super_admins'))->toBe(['bigboss']);
});

it('finds people with roles on three or more sites across installs', function (): void {
    [$a] = makeInstall();
    [$b] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);
    $first = acct($a, 10, ['user_login' => 'everywhere', 'roles_by_blog' => [1 => ['editor'], 2 => ['author']]]);
    acct($b, 11, ['user_login' => 'everywhere', 'identity_id' => $first->identity_id]);
    acct($a, 12, ['user_login' => 'twosites', 'roles_by_blog' => [1 => ['editor'], 2 => ['editor']]]);
    $this->actingAs(User::factory()->create());

    expect(listed('multi_site'))->toBe(['everywhere', 'everywhere']);
});

it('exports a list as CSV for operators and reviewers, and audits it', function (string $role): void {
    estateForAccounts();
    $user = User::factory()->role($role)->create();

    $response = $this->actingAs($user)->get('/accounts/export?list=admins')->assertOk();

    expect($response->streamedContent())->toContain('theadmin')->not->toContain('nevers')
        ->and($response->headers->get('content-disposition'))->toContain('roll-call-accounts-admins-')
        ->and(DashboardAudit::where('action', 'export')->where('user_id', $user->id)->value('target'))->toBe('accounts:admins');
})->with(['operator', 'reviewer']);

it('refuses exports to auditors', function (): void {
    estateForAccounts();

    $this->actingAs(User::factory()->role(User::AUDITOR)->create())->get('/accounts/export?list=admins')->assertForbidden();
    $this->actingAs(User::factory()->role(User::AUDITOR)->create())->get('/accounts')->assertOk()->assertDontSee('Download CSV');
});

it('neutralizes spreadsheet formulas in exported text', function (): void {
    [$install] = makeInstall();
    acct($install, 1, ['user_login' => '=HYPERLINK("x")', 'roles_by_blog' => [1 => ['administrator']]]);

    $csv = $this->actingAs(User::factory()->create())->get('/accounts/export?list=admins')->streamedContent();

    expect($csv)->toContain("'=HYPERLINK");
});
