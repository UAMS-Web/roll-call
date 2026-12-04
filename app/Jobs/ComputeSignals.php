<?php

namespace App\Jobs;

use App\Services\AlertDispatcher;
use App\Services\SignalEngine;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs the signal rules over recently received events, then sends any immediate alerts.
 */
class ComputeSignals implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // A property default has no line the coverage driver records; JobsTest asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $timeout = 600;

    // As above.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $uniqueFor = 600;

    public function handle(SignalEngine $engine, AlertDispatcher $alerts): void
    {
        $result = $engine->run();
        $alerts->dispatch($result['created']);
    }
}
