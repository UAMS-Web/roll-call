<?php

use App\Models\DashboardAudit;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;

function currentCode(User $user): string
{
    return (new Google2FA)->getCurrentOtp($user->totp_secret);
}

it('sends guests to the login page', function (): void {
    $this->get('/')->assertRedirect('/login');
    $this->get('/activity')->assertRedirect('/login');
});

it('signs in with password then TOTP, and audits it', function (): void {
    $user = User::factory()->role(User::REVIEWER)->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertRedirect('/login/totp');
    $this->assertGuest();

    $this->post('/login/totp', ['code' => currentCode($user)])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);

    expect(DashboardAudit::where('action', 'login')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('does not sign in on a wrong password', function (): void {
    User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'wrong'])->assertSessionHasErrors('email');
    $this->assertGuest();
    expect(DashboardAudit::where('action', 'login_failed')->count())->toBe(1);
});

it('does not sign in on a wrong TOTP code', function (): void {
    User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse']);
    $this->post('/login/totp', ['code' => '000000'])->assertSessionHasErrors('code');

    $this->assertGuest();
});

it('refuses a TOTP code that was already used', function (): void {
    $user = User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);
    $code = currentCode($user);

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse']);
    $this->post('/login/totp', ['code' => $code])->assertRedirect('/');
    $this->post('/logout');

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse']);
    $this->post('/login/totp', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('skips the TOTP step for nobody: going straight to it without a password redirects', function (): void {
    $this->get('/login/totp')->assertRedirect('/login');
    $this->post('/login/totp', ['code' => '123456'])->assertRedirect('/login');
    $this->assertGuest();
});

it('refuses a user with no enrolled authenticator', function (): void {
    User::factory()->withoutTotp()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertSessionHasErrors('email');
    $this->get('/login/totp')->assertRedirect('/login');
});

it('refuses a disabled user and logs out one already signed in', function (): void {
    $user = User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->actingAs($user)->get('/')->assertOk();
    $user->forceFill(['disabled_at' => now()])->save();
    $this->get('/')->assertRedirect('/login');

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertSessionHasErrors('email');
});

it('throttles repeated password attempts', function (): void {
    User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    foreach (range(1, 5) as $i) {
        $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'wrong']);
    }

    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertStatus(429);
});

it('lets only operators into Horizon', function (): void {
    $this->actingAs(User::factory()->role(User::REVIEWER)->create())->get('/horizon')->assertForbidden();
    $this->actingAs(User::factory()->role(User::OPERATOR)->create())->get('/horizon')->assertOk();
});

afterEach(fn () => Cache::flush());

it('prints the current code only in the local environment', function (): void {
    $user = User::factory()->create(['email' => 'nhale@example.org']);

    $this->artisan('rollcall:totp-code', ['email' => 'nhale@example.org'])->assertFailed();

    app()->detectEnvironment(fn (): string => 'local');
    $this->artisan('rollcall:totp-code', ['email' => 'nhale@example.org'])
        ->expectsOutputToContain('Good for about')
        ->assertSuccessful();
});
