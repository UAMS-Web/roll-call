<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Batch;
use App\Services\BatchRecovery;
use Illuminate\Console\Command;

class Batches extends Command
{
    protected $signature = 'rollcall:batches {--retry : Put them back on the queue now}';

    protected $description = 'List data the hub accepted but has not processed';

    public function handle(BatchRecovery $recovery): int
    {
        $batches = Batch::query()->unprocessed()->with('install')->orderBy('received_at')
            ->get(['id', 'install_id', 'stream', 'item_count', 'received_at', 'status', 'error']);

        if ($batches->isEmpty()) {
            $this->info('Everything the hub accepted has been processed.');

            return self::SUCCESS;
        }

        $this->table(['Batch', 'Install', 'Stream', 'Items', 'Received (UTC)', 'Status', 'Error'], $batches->map(fn (Batch $b): array => [
            $b->id, $b->install->name, $b->stream, $b->item_count, $b->received_at->format('Y-m-d H:i:s'), $b->status, $b->error ?? '-',
        ])->all());

        if ($this->option('retry')) {
            $this->info($recovery->requeueAll().' queued again.');
        } else {
            $this->line('Roll Call tries these again by itself every hour. To try them now, add --retry.');
        }

        return self::SUCCESS;
    }
}
