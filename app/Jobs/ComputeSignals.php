<?php

namespace App\Jobs;

use App\Models\Heartbeat;
use App\Services\AlertDispatcher;
use App\Services\SignalEngine;
use App\Support\Value;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Runs the signal rules over recently received events, then sends any immediate alerts. After a
 * stoppage it then checks what arrived during it, up to the signals lookback.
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
        $started = now();
        $last = Heartbeat::last(Heartbeat::SIGNALS);

        // What is arriving now comes first, so that a long stoppage cannot hold it up.
        $this->check($engine, $alerts, $last ?? $started);

        if ($last?->lt($started->copy()->subMinutes(SignalEngine::WINDOW_MINUTES))) {
            // An event is stored a little after the time it is marked received.
            $from = $last->copy()->subMinutes(SignalEngine::WINDOW_MINUTES);
            $this->check($engine, $alerts, $last, $from->max($started->copy()->subHours(Value::int(config('rollcall.signals.lookback_hours')))));
        }

        Heartbeat::beat(Heartbeat::SIGNALS, $started);
    }

    private function check(SignalEngine $engine, AlertDispatcher $alerts, Carbon $last, ?Carbon $from = null): void
    {
        $result = $engine->run(receivedFrom: $from);

        foreach ($result['failed'] as $rule) {
            $alerts->warn('rule:'.$rule.':'.now()->toDateString(), 'An alert rule is failing: '.$rule,
                'The rule "'.$rule.'" stopped with an error, so it may be missing things. The other rules still run. The error is in the hub\'s log. Once it is fixed, run "php artisan rollcall:signals --backfill-days=1" to check what it missed.');
        }

        // Everything here has only just arrived, so a finding from a while ago is one whose event came
        // late. Agents hold events for up to a week.
        $alerts->dispatch([...$result['created'], ...$alerts->missed($last)], now()->subDays(7));
    }
}
