<?php

namespace App\Console\Commands;

use App\Jobs\ApplyRetention;
use Illuminate\Console\Command;

class Retention extends Command
{
    protected $signature = 'rollcall:retention {--dry-run : Count what would be removed without changing anything}';

    protected $description = 'Apply the retention rules now (the scheduler also runs this daily)';

    public function handle(): int
    {
        // A flag is already a boolean; only a caller passing something else from code would differ.
        // @pest-mutate-ignore: RemoveBooleanCast
        $dry = (bool) $this->option('dry-run');
        $counts = new ApplyRetention($dry)->handle();

        $this->info($dry ? 'Dry run. Nothing changed. Rows that would be affected:' : 'Retention applied. Rows affected:');
        $this->table(['What', 'Rows'], collect($counts)->map(fn ($n, $k): array => [str_replace('_', ' ', $k), $n])->values()->all());

        return self::SUCCESS;
    }
}
