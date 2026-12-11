<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Batch;
use App\Support\Display;
use App\Support\Value;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Puts batches that were accepted but never processed back on the queue. The install deleted its copy
 * when the hub accepted the batch, so the one stored here is the only one.
 */
class BatchRecovery
{
    /** How many to queue at a time, so that a long backlog does not crowd out what is arriving. */
    public const LIMIT = 500;

    public function __construct(private readonly AlertDispatcher $alerts) {}

    /**
     * Those due for another try.
     *
     * @return int Batches queued.
     */
    public function requeue(): int
    {
        return $this->queue(Batch::query()->due());
    }

    /**
     * Every one, even those tried within the hour.
     *
     * @return int Batches queued.
     */
    public function requeueAll(): int
    {
        return $this->queue(Batch::query()->unprocessed());
    }

    /**
     * Stores an alert, once a day, for batches that have waited too long.
     */
    public function warn(): void
    {
        $stuck = Batch::query()->stuck()->with('install')->orderBy('received_at')->get(['install_id', 'received_at']);
        if ($stuck->isEmpty()) {
            return;
        }

        $lines = [];
        foreach ($stuck->groupBy('install_id') as $batches) {
            $oldest = $batches->firstOrFail();
            $lines[] = '- '.$oldest->install->name.': '.$batches->count().' '.Str::plural('batch', $batches->count()).', the oldest from '.Display::time($oldest->received_at).' Central';
        }

        $days = Value::int(config('rollcall.retention.raw_ips'));
        $this->alerts->warn(
            'batches:'.now()->toDateString(),
            'Data from '.count($lines).' '.Str::plural('install', count($lines)).' is not being processed',
            "Roll Call accepted this data but has not processed it, so it is missing from the dashboard and from alerts:\n\n".implode("\n", $lines)
            ."\n\nRoll Call tries again every hour. After {$days} days it erases what is still unprocessed, because it holds raw IP addresses. Run \"php artisan rollcall:batches\" to see the errors.",
        );
    }

    /**
     * @param  Builder<Batch>  $query
     */
    private function queue(Builder $query): int
    {
        $batches = $query
            // Those tried longest ago come first, so that a batch that always fails does not hold back the rest.
            ->orderByRaw('requeued_at nulls first')
            ->orderBy('received_at')
            ->limit(self::LIMIT)
            // Not what was sent, which can be 10 MB a batch.
            ->get(['id', 'install_id', 'stream', 'sequence']);

        $queued = 0;
        foreach ($batches as $batch) {
            if ($this->isSuperseded($batch)) {
                $batch->forceFill(['status' => 'superseded', 'processed_at' => now(), 'payload' => null])->save();

                continue;
            }

            $batch->queue();
            $batch->forceFill(['requeued_at' => now()])->save();
            $queued++;
        }

        return $queued;
    }

    /**
     * Whether a later census from the same install has been applied. A census says who is signed in at
     * one moment, so an old one would show sessions as open that have since ended.
     */
    private function isSuperseded(Batch $batch): bool
    {
        return $batch->stream === 'sessions' && Batch::query()
            ->where('install_id', $batch->install_id)
            ->where('stream', 'sessions')
            ->where('status', 'processed')
            ->where('sequence', '>', $batch->sequence)
            ->exists();
    }
}
