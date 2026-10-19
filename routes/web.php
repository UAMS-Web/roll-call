<?php

declare(strict_types=1);

use App\Http\Controllers\AccountExportController;
use App\Http\Controllers\Auth\EntraLoginController;
use App\Http\Controllers\Auth\LocalLoginController;
use App\Http\Controllers\EventExportController;
use App\Livewire\Accounts;
use App\Livewire\ActiveNow;
use App\Livewire\ActivityFeed;
use App\Livewire\Alerts;
use App\Livewire\BlocklistPage;
use App\Livewire\CurrentlyLoggedIn;
use App\Livewire\FailedLogins;
use App\Livewire\KnownNetworks;
use App\Livewire\MostLogins;
use App\Livewire\MultipleIps;
use App\Livewire\PersonPage;
use App\Livewire\Reports;
use App\Livewire\SiteHealth;
use App\Livewire\SitePage;
use Illuminate\Support\Facades\Route;

Route::get('/login', [LocalLoginController::class, 'show'])->name('login');
Route::post('/login', [LocalLoginController::class, 'password'])->middleware('throttle:login')->name('login.password');
Route::get('/login/totp', [LocalLoginController::class, 'showTotp'])->name('login.totp');
Route::post('/login/totp', [LocalLoginController::class, 'totp'])->middleware('throttle:totp')->name('login.totp.verify');
// Microsoft Entra ID. Always registered (so route:cache does not depend on the mode); 404 unless ROLLCALL_AUTH=sso.
Route::get('/auth/entra/redirect', [EntraLoginController::class, 'redirect'])->middleware('throttle:sso')->name('login.entra');
Route::get('/auth/entra/callback', [EntraLoginController::class, 'callback'])->middleware('throttle:sso')->name('login.entra.callback');

Route::middleware(['auth', 'audit', 'scope'])->group(function (): void {
    Route::post('/logout', [LocalLoginController::class, 'logout'])->name('logout');

    Route::get('/', CurrentlyLoggedIn::class)->name('dashboard');
    Route::get('/active', ActiveNow::class)->name('active');
    Route::get('/logins', MostLogins::class)->name('logins');
    Route::get('/failed', FailedLogins::class)->name('failed');
    Route::get('/activity', ActivityFeed::class)->name('activity');
    Route::get('/health', SiteHealth::class)->name('health');
    Route::get('/sites/{site}', SitePage::class)->whereNumber('site')->name('site');
    Route::get('/accounts', Accounts::class)->name('accounts');
    Route::get('/accounts/export', AccountExportController::class)->middleware('can:export')->name('accounts.export');
    Route::get('/people/{identity}', PersonPage::class)->name('person');
    Route::get('/alerts', Alerts::class)->name('alerts');
    Route::get('/multiple-ips', MultipleIps::class)->name('multiple-ips');
    Route::get('/reports', Reports::class)->name('reports');
    Route::get('/reports/export', EventExportController::class)->middleware('can:export')->name('reports.export');
    Route::get('/networks', KnownNetworks::class)->name('networks');
    Route::get('/blocklist', BlocklistPage::class)->name('blocklist');
});
