<?php

namespace App\Providers;

use App\Http\Middleware\AuditLivewireUpdate;
use App\Http\Middleware\VerifyInstallSignature;
use App\Models\Install;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $limited = fn () => new JsonResponse(['status' => 'rate_limited'], 429);

        // Before the signature check: a coarse per-address cap so unsigned floods stay cheap.
        RateLimiter::for('rollcall-ingest-ip', fn (Request $request) => Limit::perMinute(600)->by('ip:'.$request->ip())->response($limited));

        // After the signature check, so nobody can spend another install's allowance.
        RateLimiter::for('rollcall-ingest', function (Request $request) use ($limited) {
            $install = $request->attributes->get(VerifyInstallSignature::INSTALL_ATTRIBUTE);
            $key = $install instanceof Install ? 'install:'.$install->id : 'ip:'.$request->ip();

            return Limit::perMinute((int) config('rollcall.ingest.rate_per_minute'))->by($key)->response($limited);
        });

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('totp', fn (Request $request) => Limit::perMinute(5)->by('totp|'.$request->session()->get('rollcall.pending_user_id').'|'.$request->ip()));

        // Every dashboard action, not just page views, lands in dashboard_audit.
        Livewire::setUpdateRoute(function ($handle) {
            return Route::post('/livewire/update', $handle)->middleware(['web', 'auth', AuditLivewireUpdate::class]);
        });
    }
}
