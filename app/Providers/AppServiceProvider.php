<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\AuditLivewireUpdate;
use App\Http\Middleware\VerifyInstallSignature;
use App\Models\Install;
use App\Models\User;
use App\Support\Value;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use SocialiteProviders\Azure\AzureExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Only listed proxies may set the client IP; with none listed, headers like X-Forwarded-For are ignored.
        if ((array) config('rollcall.trusted_proxies') !== []) {
            // The config file always gives a list; the cast is for the type.
            // @pest-mutate-ignore: RemoveArrayCast
            TrustProxies::at((array) config('rollcall.trusted_proxies'));
        }

        $limited = fn (): JsonResponse => new JsonResponse(['status' => 'rate_limited'], 429);

        // Before the signature check: a coarse per-address cap so unsigned floods stay cheap.
        RateLimiter::for('rollcall-ingest-ip', fn (Request $request) => Limit::perMinute(600)->by('ip:'.$request->ip().'|'.substr((string) $request->header('X-RollCall-Install', ''), 0, 26))->response($limited));

        // After the signature check, so nobody can spend another install's allowance.
        RateLimiter::for('rollcall-ingest', function (Request $request) use ($limited) {
            $install = $request->attributes->get(VerifyInstallSignature::INSTALL_ATTRIBUTE);
            $key = $install instanceof Install ? 'install:'.$install->id : 'ip:'.$request->ip();

            return Limit::perMinute(Value::int(config('rollcall.ingest.rate_per_minute')))->by($key)->response($limited);
        });

        // Password step: 5 a minute per email and address, and 20 a minute per address across all emails.
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(5)->by(strtolower(Value::string($request->input('email'))).'|'.$request->ip()),
            Limit::perMinute(20)->by('login-ip|'.$request->ip()),
        ]);
        // Code step: 5 a minute per user and address, and 10 an hour per user from anywhere.
        RateLimiter::for('totp', fn (Request $request): array => [
            Limit::perMinute(5)->by('totp|'.Value::string($request->session()->get('rollcall.pending_user_id')).'|'.$request->ip()),
            Limit::perHour(10)->by('totp-user|'.Value::string($request->session()->get('rollcall.pending_user_id'))),
        ]);

        // Entra ID steps carry no email to key on, so only the per-address cap applies (each step counted on its own).
        RateLimiter::for('sso', fn (Request $request) => Limit::perMinute(20)->by('sso|'.$request->path().'|'.$request->ip()));

        // Adds the 'azure' driver to Socialite for Entra ID sign-in (ROLLCALL_AUTH=sso).
        Event::listen(SocialiteWasCalled::class, [AzureExtendSocialite::class, 'handle']);

        // Operators and reviewers may export and add notes; only operators merge and split people.
        Gate::define('export', fn (User $user): bool => $user->canExport());
        Gate::define('add-note', fn (User $user): bool => in_array($user->role, [User::OPERATOR, User::REVIEWER], true));
        Gate::define('manage-identities', fn (User $user): bool => $user->isOperator());
        Gate::define('acknowledge-signals', fn (User $user): bool => $user->isOperator());
        Gate::define('manage-networks', fn (User $user): bool => $user->isOperator());
        Gate::define('manage-blocklist', fn (User $user): bool => $user->isOperator());

        // Emails escape Markdown link syntax, so a WordPress display name cannot become a link in an alert.
        Markdown::withSecuredEncoding();

        // Every dashboard action, not just page views, lands in dashboard_audit.
        Livewire::setUpdateRoute(fn (array $handle, string $path) => Route::post($path, $handle)->middleware(['web', 'auth', AuditLivewireUpdate::class]));
    }
}
