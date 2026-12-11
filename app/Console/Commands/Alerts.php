<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Heartbeat;
use App\Services\AlertDispatcher;
use App\Services\BatchRecovery;
use App\Support\Display;
use App\Support\Value;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Runs in the scheduler, not on the queue, so that it still works when the queue does not.
 */
class Alerts extends Command
{
    protected $signature = 'rollcall:alerts';

    protected $description = 'Send alerts that are still waiting, and warn when the signal rules stop or data is not being processed';

    public function handle(AlertDispatcher $alerts, BatchRecovery $batches): int
    {
        $stopped = Heartbeat::signalsStoppedAt();
        if ($stopped instanceof Carbon) {
            $alerts->warn('stopped:'.$stopped->getTimestamp(), 'Alert checks have stopped',
                'Roll Call last finished checking for alerts '.Display::time($stopped).' Central. Nothing new has been found since. Check that Horizon is running. When it is, Roll Call checks what it missed, up to '.Value::int(config('rollcall.signals.lookback_hours')).' hours back; for longer, run "php artisan rollcall:signals --backfill-days=N".');
            $this->warn('The signal rules last finished '.Display::time($stopped).' Central.');
        }

        $batches->warn();
        $this->info($alerts->deliver().' alerts sent.');

        return self::SUCCESS;
    }
}
