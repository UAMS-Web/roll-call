<?php

use App\Jobs\ApplyRetention;
use App\Jobs\ComputeSignals;
use App\Jobs\RequeueBatches;
use App\Jobs\SendDigest;
use Illuminate\Support\Facades\Schedule;

// Production needs `php artisan schedule:run` every minute and Horizon under a process monitor.
Schedule::job(new ApplyRetention)->dailyAt('03:15')->timezone('America/Chicago')->onOneServer()->name('rollcall-retention');
// A failed job's error message can quote raw IP addresses.
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::job(new ComputeSignals)->everyFiveMinutes()->name('rollcall-signals');
Schedule::job(new RequeueBatches)->everyFifteenMinutes()->name('rollcall-requeue');
Schedule::command('rollcall:alerts')->everyFiveMinutes()->name('rollcall-alerts');
Schedule::command('rollcall:geoip-update')->weeklyOn(3, '04:00')->timezone('America/Chicago')->name('rollcall-geoip');
Schedule::job(new SendDigest('daily'))->dailyAt('07:00')->timezone('America/Chicago')->name('rollcall-digest-daily');
Schedule::job(new SendDigest('weekly'))->weeklyOn(1, '07:00')->timezone('America/Chicago')->name('rollcall-digest-weekly');
