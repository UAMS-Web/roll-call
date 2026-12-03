<?php

namespace App\Console\Commands;

use App\Services\AlertDispatcher;
use App\Services\SignalEngine;
use App\Support\Value;
use Illuminate\Console\Command;

class Signals extends Command
{
    protected $signature = 'rollcall:signals
        {--backfill-days= : Check every event from this many days back instead of only recent arrivals}
        {--no-alerts : Record signals without sending alerts}';

    protected $description = 'Run the signal rules now (the scheduler runs them every 5 minutes)';

    public function handle(SignalEngine $engine, AlertDispatcher $alerts): int
    {
        $days = $this->option('backfill-days');
        $result = $engine->run(null, $days !== null ? now()->subDays((int) $days) : null);
        $sent = $this->option('no-alerts') ? 0 : $alerts->dispatch($result['created']);

        $byKind = collect($result['created'])->countBy('kind')->sortKeys();
        $this->info(count($result['created']).' new signals, '.$result['touched'].' findings checked, '.$sent.' alerts sent.');
        foreach ($byKind as $kind => $n) {
            $this->line("  {$kind}: ".Value::string($n));
        }

        return self::SUCCESS;
    }
}
