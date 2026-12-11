<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AccountsController;
use App\Http\Controllers\Api\EventsController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\SessionsController;
use App\Http\Middleware\ThrottleInstall;
use App\Http\Middleware\VerifyInstallSignature;
use Illuminate\Support\Facades\Route;

// Agent ingest. Signed with the install key; see docs/api.md. There is no read, update, or delete route for events.
Route::prefix('v1')
    ->middleware(['throttle:rollcall-ingest-ip', VerifyInstallSignature::class, ThrottleInstall::class])
    ->group(function (): void {
        Route::post('events', EventsController::class)->name('api.events');
        Route::post('sessions', SessionsController::class)->name('api.sessions');
        Route::post('health', HealthController::class)->name('api.health');
        Route::post('accounts', AccountsController::class)->name('api.accounts');
    });
