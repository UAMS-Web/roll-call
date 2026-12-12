<?php

use App\Http\Controllers\Auth\EntraLoginController;
use App\Models\DashboardAudit;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;

const ENTRA_TENANT = '00000000-0000-4000-8000-000000000001';

function useSso(bool $fallback = false): void
{
    config([
        'rollcall.auth' => 'sso',
        'rollcall.local_fallback' => $fallback,
        'services.azure.client_id' => 'test-client-id',
        'services.azure.client_secret' => 'test-client-secret',
        'services.azure.tenant' => ENTRA_TENANT,
        'services.azure.redirect' => 'https://roll-call.test/auth/entra/callback',
    ]);
}

/**
 * Makes the next Entra callback return this account (or throw this exception), in place of Microsoft.
 */
function entraReturns(string $email, string $objectId, ?Exception $error = null): void
{
    $account = (new SocialiteUser)->map(['id' => $objectId, 'email' => $email, 'name' => 'Test Person']);
    $provider = Mockery::mock(Provider::class);
    $error instanceof Exception ? $provider->shouldReceive('user')->andThrow($error) : $provider->shouldReceive('user')->andReturn($account);

    Socialite::swap(new class($provider)
    {
        public function __construct(private Provider $provider) {}

        public function driver(?string $name = null): Provider
        {
            return $this->provider;
        }
    });
}

function lastSsoRefusal(): ?DashboardAudit
{
    return DashboardAudit::query()->where('action', 'login_failed')->where('target', 'sso')->latest('id')->first();
}

afterEach(fn () => Cache::flush());

it('signs in an existing active user by email, binds the object ID, and audits it', function (): void {
    useSso();
    $user = User::factory()->role(User::REVIEWER)->create(['email' => 'nhale@example.org']);
    entraReturns('NHale@Example.org', 'oid-1111');
    $this->freezeTime();
    // A stale idle stamp in the browser's session must not end the new sign-in.
    $this->withSession(['rollcall.active_at' => now()->subDay()->getTimestamp()]);

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->entra_object_id)->toBe('oid-1111')
        ->and($user->fresh()->last_login_at)->not->toBeNull()
        ->and(session('rollcall.authenticated_at'))->toBeInt()
        ->and(session('rollcall.active_at'))->toBe(now()->getTimestamp());
    $audit = DashboardAudit::query()->where('action', 'login')->where('user_id', $user->id)->sole();
    expect($audit->target)->toBe('sso')->and($audit->detail)->toMatchArray(['role' => 'reviewer', 'object_id_bound' => true]);

    $this->get('/')->assertOk();
});

it('refuses an email that is not a hub user, audits it, and never creates a user', function (): void {
    useSso();
    User::factory()->create(['email' => 'nhale@example.org']);
    entraReturns('stranger@example.org', 'oid-2222');

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login')->assertSessionHasErrors('sso');

    $this->assertGuest();
    expect(User::count())->toBe(1)
        ->and(lastSsoRefusal()?->detail)->toMatchArray(['reason' => 'no_match', 'email_domain' => 'example.org'])
        ->and(lastSsoRefusal()?->user_id)->toBeNull();
});

it('refuses a disabled user with the same message as an unknown email', function (): void {
    useSso();
    $refused = ['sso' => 'That Microsoft account cannot sign in to Roll Call. Ask a Roll Call operator if you need access.'];
    User::factory()->create(['email' => 'nhale@example.org', 'disabled_at' => now()]);

    entraReturns('nhale@example.org', 'oid-3333');
    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login')->assertSessionHasErrors($refused);
    $this->assertGuest();
    expect(lastSsoRefusal()?->detail['reason'])->toBe('disabled');

    entraReturns('nobody@example.org', 'oid-4444');
    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login')->assertSessionHasErrors($refused);
    expect(lastSsoRefusal()?->detail['reason'])->toBe('no_match');
});

it('refuses a different Entra account once the object ID is bound', function (): void {
    useSso();
    $user = User::factory()->create(['email' => 'nhale@example.org']);
    entraReturns('nhale@example.org', 'oid-5555');
    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/');
    $this->post('/logout');
    $this->assertGuest();

    entraReturns('nhale@example.org', 'oid-6666');
    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login')->assertSessionHasErrors('sso');

    $this->assertGuest();
    expect($user->fresh()->entra_object_id)->toBe('oid-5555')
        ->and(lastSsoRefusal()?->detail['reason'])->toBe('object_id_mismatch')
        ->and(lastSsoRefusal()?->user_id)->toBe($user->id);
});

it('refuses to bind an object ID that another user already holds', function (): void {
    useSso();
    User::factory()->create(['email' => 'first@example.org'])->forceFill(['entra_object_id' => 'oid-7777'])->save();
    $second = User::factory()->create(['email' => 'second@example.org']);
    entraReturns('second@example.org', 'oid-7777');

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login');

    $this->assertGuest();
    expect($second->fresh()->entra_object_id)->toBeNull()
        ->and(lastSsoRefusal()?->detail['reason'])->toBe('object_id_in_use');
});

it('audits a callback that Microsoft did not complete', function (): void {
    useSso();
    entraReturns('', '', new InvalidStateException);

    $this->get('/auth/entra/callback?state=forged')->assertRedirect('/login')->assertSessionHasErrors('sso');

    $this->assertGuest();
    expect(lastSsoRefusal()?->detail)->toMatchArray(['reason' => 'provider_error', 'error' => 'InvalidStateException']);
});

it('sends the browser to the configured tenant, and refuses a shared tenant', function (): void {
    useSso();
    $location = $this->get('/auth/entra/redirect')->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith('https://login.microsoftonline.com/'.ENTRA_TENANT.'/oauth2/v2.0/authorize')
        ->toContain('client_id=test-client-id')
        ->toContain(urlencode('https://roll-call.test/auth/entra/callback'));

    config(['services.azure.tenant' => 'common']);
    $this->get('/auth/entra/redirect')->assertRedirect('/login')->assertSessionHasErrors('sso');
    expect(lastSsoRefusal()?->detail['reason'])->toBe('not_configured');
});

it('shows only the Microsoft button on the login page in sso mode', function (): void {
    useSso();

    $this->get('/login')->assertOk()->assertSee('Sign in with Microsoft')->assertDontSee('name="password"', false);

    config(['rollcall.local_fallback' => true]);
    $this->get('/login')->assertOk()->assertSee('Sign in with Microsoft')->assertSee('Operator break-glass sign-in')->assertSee('name="password"', false);
});

it('hides the Entra routes when ROLLCALL_AUTH=local', function (): void {
    config(['rollcall.auth' => 'local']);

    $this->get('/auth/entra/redirect')->assertNotFound();
    $this->get('/auth/entra/callback?code=x&state=y')->assertNotFound();
    $this->get('/login')->assertOk()->assertDontSee('Sign in with Microsoft');
});

it('refuses the local password form in sso mode unless break-glass is on, and then only for operators', function (): void {
    useSso();
    User::factory()->role(User::OPERATOR)->create(['email' => 'operator@example.org', 'password' => 'correct horse']);
    User::factory()->role(User::REVIEWER)->create(['email' => 'reviewer@example.org', 'password' => 'correct horse']);

    $this->post('/login', ['email' => 'operator@example.org', 'password' => 'correct horse'])->assertNotFound();
    $this->post('/login/totp', ['code' => '123456'])->assertNotFound();
    $this->assertGuest();

    config(['rollcall.local_fallback' => true]);
    $this->post('/login', ['email' => 'reviewer@example.org', 'password' => 'correct horse'])->assertSessionHasErrors('email');
    expect(DashboardAudit::query()->where('action', 'login_failed')->latest('id')->first()?->detail)->toMatchArray(['reason' => 'fallback_operators_only']);

    $this->post('/login', ['email' => 'operator@example.org', 'password' => 'correct horse'])->assertRedirect('/login/totp');
});

it('is set up only with a client, a secret, and one tenant', function (array $change, bool $configured): void {
    useSso();
    config($change);

    expect(EntraLoginController::configured())->toBe($configured);
})->with([
    'complete' => [[], true],
    'no client id' => [['services.azure.client_id' => ''], false],
    'no secret' => [['services.azure.client_secret' => ''], false],
    'no tenant' => [['services.azure.tenant' => ''], false],
    'common' => [['services.azure.tenant' => 'common'], false],
    'organizations' => [['services.azure.tenant' => 'organizations'], false],
    'consumers' => [['services.azure.tenant' => 'consumers'], false],
    'shared, in capitals and spaces' => [['services.azure.tenant' => ' Common '], false],
]);

it('turns the callback away when sign-in is not set up', function (): void {
    useSso();
    config(['services.azure.client_id' => '']);
    entraReturns('nhale@example.org', 'oid-1111');

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login')
        ->assertSessionHasErrors(['sso' => 'Microsoft sign-in is not set up on this hub yet.']);

    expect(lastSsoRefusal()?->detail)->toBe(['reason' => 'not_configured']);
});

it('reads the email and object ID without surrounding spaces', function (): void {
    useSso();
    $user = User::factory()->create(['email' => 'nhale@example.org']);
    entraReturns(' nhale@example.org ', ' oid-1111 ');

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/');

    expect($user->fresh()->entra_object_id)->toBe('oid-1111');
});

it('refuses an account that gives no email or no object ID', function (string $email, string $objectId): void {
    useSso();
    User::factory()->create(['email' => 'nhale@example.org']);
    entraReturns($email, $objectId);

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login');

    expect(lastSsoRefusal()?->detail['reason'])->toBe('missing_claims');
})->with([
    'no email' => ['', 'oid-1111'],
    'no object ID' => ['nhale@example.org', ''],
]);

it('records an empty domain for a sign-in name with none', function (): void {
    useSso();
    entraReturns('nhale', 'oid-1111');

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/login');

    expect(lastSsoRefusal()?->detail)->toEqual(['reason' => 'no_match', 'email_domain' => '']);
});

it('says when a sign-in bound nothing, and does not keep a planted form token', function (): void {
    useSso();
    $user = User::factory()->create(['email' => 'nhale@example.org']);
    $user->forceFill(['entra_object_id' => 'oid-1111'])->save();
    entraReturns('nhale@example.org', 'oid-1111');

    $this->withSession(['_token' => 'planted'])->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/');

    expect(session()->token())->not->toBe('planted')
        ->and(DashboardAudit::query()->where('action', 'login')->sole()->detail['object_id_bound'])->toBeFalse();
});

it('renews the session again after signing in with Microsoft', function (): void {
    useSso();
    User::factory()->create(['email' => 'nhale@example.org']);
    entraReturns('nhale@example.org', 'oid-1111');
    $atLogin = [];
    Event::listen(Login::class, function () use (&$atLogin): void {
        $atLogin = [session()->getId(), session()->token()];
    });

    $this->get('/auth/entra/callback?code=x&state=y')->assertRedirect('/');

    expect($atLogin)->toHaveCount(2)
        ->and(session()->getId())->not->toBe($atLogin[0])
        ->and(session()->token())->not->toBe($atLogin[1]);
});
