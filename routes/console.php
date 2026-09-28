<?php

use App\Jobs\ApplyRetention;
use Illuminate\Support\Facades\Schedule;

// Production needs `php artisan schedule:run` every minute and Horizon under a process monitor.
Schedule::job(new ApplyRetention)->dailyAt('03:15')->timezone('America/Chicago')->onOneServer()->name('rollcall-retention');
Schedule::command('horizon:snapshot')->everyFiveMinutes();
