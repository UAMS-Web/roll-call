<?php

use App\Models\DashboardAudit;
use App\Models\User;
use App\Support\Value;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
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

/** Where the password step leaves the session. */
function pendingSignIn(User|string $user, int $secondsAgo = 0): array
{
    return ['rollcall.pending_user_id' => $user instanceof User ? $user->id : $user, 'rollcall.pending_at' => now()->getTimestamp() - $secondsAgo];
}

/** @return list<mixed> */
function auditsOf(string $action): array
{
    return DashboardAudit::query()->where('action', $action)->orderBy('id')->get()->map->only(['target', 'detail', 'user_id'])->all();
}

/** Switches to Entra sign-in with the local form left open for operators. */
function breakGlass(): void
{
    config(['rollcall.auth' => 'sso', 'rollcall.local_fallback' => true]);
}

it('sends a signed-in user past the sign-in page', function (): void {
    $this->actingAs(User::factory()->create())->get('/login')->assertRedirect('/');
});

it('refuses a password form that is not filled in properly', function (array $form, string $field): void {
    $this->post('/login', $form)->assertSessionHasErrors($field);

    expect(auditsOf('login_failed'))->toBe([]);
})->with([
    'no email' => [['password' => 'x'], 'email'],
    'not an email' => [['email' => 'nhale', 'password' => 'x'], 'email'],
    'a long email' => [['email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63).'.org', 'password' => 'x'], 'email'],
    'no password' => [['email' => 'nhale@example.org'], 'password'],
    'a password that is not text' => [['email' => 'nhale@example.org', 'password' => ['x']], 'password'],
    'a long password' => [['email' => 'nhale@example.org', 'password' => str_repeat('x', 256)], 'password'],
]);

it('reads the email in either case, and records only its domain, as typed, on a refusal', function (): void {
    $user = User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'NHale@Example.org', 'password' => 'wrong']);

    expect(auditsOf('login_failed'))->toBe([['target' => 'password', 'detail' => ['email_domain' => 'Example.org'], 'user_id' => $user->id]]);

    $this->post('/login', ['email' => 'NHale@Example.org', 'password' => 'correct horse'])->assertRedirect('/login/totp');
});

it('records why a right password was still refused', function (): void {
    $reviewer = User::factory()->role(User::REVIEWER)->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);
    $new = User::factory()->withoutTotp()->create(['email' => 'tokafor@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'tokafor@example.org', 'password' => 'correct horse']);
    breakGlass();
    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertSessionHasErrors('email');

    expect(auditsOf('login_failed'))->toBe([
        ['target' => 'totp_not_enrolled', 'detail' => null, 'user_id' => $new->id],
        ['target' => 'password', 'detail' => ['reason' => 'fallback_operators_only'], 'user_id' => $reviewer->id],
    ]);
});

it('has no code page where the local form is closed', function (): void {
    config(['rollcall.auth' => 'sso', 'rollcall.local_fallback' => false]);

    $this->withSession(['rollcall.pending_user_id' => 1])->get('/login/totp')->assertNotFound();
});

it('takes a code up to five minutes after the password', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();

    $this->withSession(pendingSignIn($user, 300))->post('/login/totp', ['code' => currentCode($user)])->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});

it('starts again when the code comes later than that', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();

    $this->withSession(pendingSignIn($user, 301))->post('/login/totp', ['code' => currentCode($user)])
        ->assertRedirect('/login')->assertSessionHasErrors(['email' => 'That took too long. Sign in again.'])
        ->assertSessionMissing('rollcall.pending_user_id')->assertSessionMissing('rollcall.pending_at');

    $this->assertGuest();
});

it('drops a half-finished sign-in that may no longer finish', function (Closure $spoil): void {
    $user = User::factory()->role(User::REVIEWER)->create();
    $pending = pendingSignIn($user);
    $spoil($user);

    $this->withSession($pending)->post('/login/totp', ['code' => '123456'])->assertRedirect('/login')
        ->assertSessionMissing('rollcall.pending_user_id')->assertSessionMissing('rollcall.pending_at');

    $this->assertGuest();
})->with([
    'deleted' => [fn (User $user) => $user->delete()],
    'disabled' => [fn (User $user) => $user->forceFill(['disabled_at' => now()])->save()],
    'no authenticator' => [fn (User $user) => $user->forceFill(['totp_secret' => null])->save()],
    'not an operator, in break-glass' => [fn (User $user) => breakGlass()],
]);

it('reads an empty pending user as nobody', function (): void {
    User::factory()->create();

    $this->withSession(pendingSignIn(''))->post('/login/totp', ['code' => '123456'])->assertRedirect('/login');
});

it('refuses a code that is not six digits before checking it', function (array $form): void {
    $user = User::factory()->create();

    $this->withSession(pendingSignIn($user))->post('/login/totp', $form)->assertSessionHasErrors('code');

    expect(auditsOf('login_failed'))->toBe([]);
})->with([
    'none' => [[]],
    'five digits' => [['code' => '12345']],
]);

it('checks a code one step either side, newer than the last one used', function (): void {
    $user = User::factory()->create();
    Cache::put('rollcall.totp_step.'.$user->id, 100);
    $google = $this->mock(Google2FA::class);
    $google->shouldReceive('verifyKeyNewer')->once()->with($user->totp_secret, '123456', 100, 1)->andReturn(false);

    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => '123456'])->assertSessionHasErrors('code');

    expect(auditsOf('login_failed'))->toBe([['target' => 'totp', 'detail' => null, 'user_id' => $user->id]]);
});

it('refuses a used code when the cache hands the step back as a string', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $code = currentCode($user);
    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => $code])->assertRedirect('/');
    $key = 'rollcall.totp_step.'.$user->id;
    // As the Redis store does with a number.
    Cache::put($key, (string) Value::int(Cache::get($key)), now()->addMinutes(5));
    Auth::logout();

    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => $code])->assertSessionHasErrors('code');

    $this->assertGuest();
});

it('refuses a code while another request for the same user is checking one', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $other = Cache::lock('rollcall.totp_lock.'.$user->id, 10);
    $other->get();

    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => currentCode($user)])->assertSessionHasErrors('code');
    $this->assertGuest();

    $other->release();
    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => currentCode($user)])->assertRedirect('/');
});

it('releases the code check after a refused code', function (): void {
    $user = User::factory()->create();
    $this->mock(Google2FA::class)->shouldReceive('verifyKeyNewer')->andReturn(false);

    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => '123456'])->assertSessionHasErrors('code');

    expect(Cache::lock('rollcall.totp_lock.'.$user->id, 10)->get())->toBeTrue();
});

it('renews the session between the password and the code', function (): void {
    User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $this->withSession(['_token' => 'planted'])->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertRedirect('/login/totp');

    expect(session()->token())->toBeString()->not->toBe('planted');
});

it('accepts a code from any step when none has been used', function (): void {
    $user = User::factory()->create();
    $this->mock(Google2FA::class)->shouldReceive('verifyKeyNewer')->once()->with($user->totp_secret, '123456', 0, 1)->andReturn(false);

    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => '123456'])->assertSessionHasErrors('code');
});

it('remembers a used code for five minutes', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $this->mock(Google2FA::class)->shouldReceive('verifyKeyNewer')->andReturn(1234);
    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => '123456']);

    $this->travel(299)->seconds();
    expect(Cache::get('rollcall.totp_step.'.$user->id))->toBe(1234);

    $this->travel(2)->seconds();
    expect(Cache::get('rollcall.totp_step.'.$user->id))->toBeNull();
});

it('finishes a sign-in with a clean, newly keyed session', function (bool $fallback): void {
    $this->freezeTime();
    if ($fallback) {
        breakGlass();
    }

    $user = User::factory()->create();

    $this->withSession(pendingSignIn($user) + ['_token' => 'planted'])->post('/login/totp', ['code' => currentCode($user)])
        ->assertRedirect('/')->assertSessionMissing('rollcall.pending_user_id')->assertSessionMissing('rollcall.pending_at')
        ->assertSessionHas('rollcall.authenticated_at', now()->getTimestamp());

    expect(session()->token())->not->toBe('planted')
        ->and($user->fresh()->last_login_at->timestamp)->toBe(now()->timestamp)
        ->and(auditsOf('login'))->toBe([['target' => null, 'detail' => ['role' => 'operator'] + ($fallback ? ['fallback' => true] : []), 'user_id' => $user->id]]);
})->with(['local' => false, 'break-glass' => true]);

it('renews the session again after signing in', function (): void {
    $user = User::factory()->create();
    $atLogin = [];
    Event::listen(Login::class, function () use (&$atLogin): void {
        $atLogin = [session()->getId(), session()->token()];
    });

    $this->withSession(pendingSignIn($user))->post('/login/totp', ['code' => currentCode($user)]);
    $after = [session()->getId(), session()->token()];

    expect($atLogin)->toHaveCount(2)
        ->and($after[0])->not->toBe($atLogin[0])
        ->and($after[1])->not->toBe($atLogin[1]);
});

it('records a sign-out and leaves nothing of the session behind', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->withSession(['kept' => 'no', '_token' => 'old'])->post('/logout');

    // Read before any session assertion: those restart the store, which would make a token by itself.
    expect(session()->token())->toBeString()->not->toBe('old');
    $response->assertRedirect('/login')->assertSessionMissing('kept');
    $this->assertGuest();
    expect(auditsOf('logout'))->toBe([['target' => null, 'detail' => null, 'user_id' => $user->id]]);
});
