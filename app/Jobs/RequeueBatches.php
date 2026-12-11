<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\BatchRecovery;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queues again what was accepted but not processed. It runs on the queue, so that it queues nothing
 * while the queue is stopped. One waits at a time, for up to six hours, so few pile up meanwhile.
 */
class RequeueBatches implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // A property default has no line the coverage driver records; BatchRecoveryTest asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $uniqueFor = 21600;

    public function handle(BatchRecovery $recovery): void
    {
        $recovery->requeue();
    }
}
