<?php

namespace App\Console\Commands;

use App\Support\EventDigest;
use App\Support\Value;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Recomputes every stored event's row hash and every batch digest from the database and compares them
 * with what ingest stored (DECISIONS.md 152). A batch is ok, pruned (rows removed by retention after their
 * period), edited (a row changed, added, or deleted early, or the batch index no longer matches its digest),
 * or unhashed (stored before digests existed). Only edited fails.
 */
class VerifyIntegrity extends Command
{
    protected $signature = 'rollcall:verify-integrity
        {--batch= : Check one batch ID}
        {--since= : Check batches received on or after this date (UTC, for example 2026-10-01)}';

    protected $description = 'Recompute event row hashes and batch digests and report any batch whose rows were changed';

    public function handle(): int
    {
        $query = DB::table('batches')
            ->where(fn (Builder $q): Builder => $q->whereNotNull('events_digest')->orWhereExists(
                fn (Builder $e): Builder => $e->select(
                    // Inside EXISTS the selected value is never read.
                    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
                    DB::raw(1),
                )->from('events')->whereColumn('events.batch_id', 'batches.id')
            ));

        $batchOption = $this->option('batch');
        if (is_string($batchOption)) {
            $query->where('id', strtolower($batchOption));
        }

        $sinceOption = $this->option('since');
        if (is_string($sinceOption)) {
            try {
                // Carbon reads a blank value as now, so an unset variable would check no batch and pass.
                throw_if(trim($sinceOption) === '', InvalidArgumentException::class);

                $query->where('received_at', '>=', Carbon::parse($sinceOption, 'UTC')->utc());
            } catch (\Throwable) {
                $this->error('--since is not a date.');

                return self::FAILURE;
            }
        }

        $counts = ['ok' => 0, 'pruned' => 0, 'unhashed' => 0, 'edited' => 0];
        $lines = [];

        // Batch IDs are ULIDs, so ID order is receive order.
        foreach ($query->lazyById(200, 'id') as $batch) {
            [$status, $detail] = $this->check($batch);
            $counts[$status]++;
            if ($status !== 'ok') {
                $lines[] = [$batch->id, $batch->received_at, $status, $detail];
            }
        }

        if (array_sum($counts) === 0) {
            $this->warn($this->option('batch') !== null ? 'No events batch with that ID.' : 'No events batches to check.');

            return $this->option('batch') !== null ? self::FAILURE : self::SUCCESS;
        }

        if ($lines !== []) {
            $this->table(['Batch', 'Received (UTC)', 'Status', 'Detail'], $lines);
        }

        $this->line(sprintf('%d batches: %d ok, %d pruned by retention, %d unhashed (before digests), %d edited.',
            array_sum($counts), $counts['ok'], $counts['pruned'], $counts['unhashed'], $counts['edited']));

        if ($counts['edited'] > 0) {
            $this->error('Not valid: stored events no longer match their hashes. See the edited batches above.');

            return self::FAILURE;
        }

        $this->info('Valid: every hashed row matches, and every missing row is past its retention period.');

        return self::SUCCESS;
    }

    /**
     * @return array{0: 'ok'|'pruned'|'unhashed'|'edited', 1: string}
     */
    private function check(\stdClass $batch): array
    {
        $rows = DB::table('events')->where('batch_id', $batch->id)->orderBy('batch_position')->orderBy('id')->get();

        if ($batch->events_digest === null) {
            // Before digests existed. Hashes on its rows without a digest would mean the digest was removed.
            $hashed = $rows->whereNotNull('row_hash')->pluck('id')->all();

            return $hashed === []
                ? ['unhashed', $rows->count().' rows stored before integrity digests']
                : ['edited', 'batch digest missing; hashed rows '.implode(', ', Value::strings($hashed))];
        }

        try {
            $index = json_decode(Value::string($batch->row_index), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $index = null;
        }

        try {
            $digest = is_array($index) && array_is_list($index) ? EventDigest::batchDigest($index) : null;
        } catch (InvalidArgumentException) {
            $digest = null; // An entry holds something no digest line can be made of.
        }

        if (! is_array($index) || $digest === null || count($index) !== Value::int($batch->event_count) || ! hash_equals(Value::string($batch->events_digest), $digest)) {
            return ['edited', 'the batch index no longer matches its digest'];
        }

        $expected = [];
        foreach ($index as $entry) {
            if (! is_array($entry) || ! array_is_list($entry) || count($entry) !== 4) {
                return ['edited', 'the batch index is malformed'];
            }

            $expected[Value::int($entry[0])] = ['class' => Value::string($entry[1]), 'at' => Value::string($entry[2]), 'hash' => Value::string($entry[3])];
        }

        $changed = [];
        $seen = [];
        foreach ($rows as $row) {
            $position = $row->batch_position === null ? null : Value::int($row->batch_position);
            $entry = $position === null ? null : ($expected[$position] ?? null);
            if ($entry === null || isset($seen[$position]) || $row->row_hash === null
                || ! hash_equals($entry['hash'], Value::string($row->row_hash))
                || ! hash_equals(Value::string($row->row_hash), EventDigest::rowHash($row))) {
                $changed[] = $row->id;
            }

            if ($position !== null) {
                // Only whether the key is there is read.
                // @pest-mutate-ignore: TrueToFalse
                $seen[$position] = true;
            }
        }

        $pruned = 0;
        $early = [];
        foreach (array_diff_key($expected, $seen) as $position => $entry) {
            if ($this->pastRetention($entry['class'], $entry['at'])) {
                $pruned++;
            } else {
                $early[] = $position;
            }
        }

        if ($changed !== [] || $early !== []) {
            $detail = [];
            if ($changed !== []) {
                // Event IDs are integers, which implode writes the same way.
                // @pest-mutate-ignore: UnwrapArrayMap
                $detail[] = 'changed or added events '.implode(', ', array_map(Value::string(...), $changed));
            }

            if ($early !== []) {
                $detail[] = 'deleted before their retention period: positions '.implode(', ', $early);
            }

            return ['edited', implode('; ', $detail)];
        }

        // The detail of a batch that is ok is never printed.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return $pruned > 0
            ? ['pruned', $pruned.' of '.count($expected).' rows removed after their retention period']
            : ['ok', ''];
    }

    private function pastRetention(string $class, string $occurredAt): bool
    {
        $key = in_array($class, ['authentication', 'identity'], true) ? 'authentication_identity_events' : 'other_events';
        $days = Value::int(config('rollcall.retention.'.$key));

        return Carbon::parse($occurredAt)->lt(now()->subDays($days));
    }
}
