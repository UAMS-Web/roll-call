<?php

namespace App\Models;

use App\Jobs\DiffSessionCensus;
use App\Jobs\IngestBatch;
use App\Jobs\SyncAccountRoster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property string $id
 * @property int $install_id
 * @property string $stream
 * @property int $sequence
 * @property string $body_hash
 * @property string $signature
 * @property int $item_count
 * @property int $stripped_meta_keys
 * @property Carbon|null $sent_at
 * @property Carbon $received_at
 * @property string|null $agent_version
 * @property array<string, mixed>|null $payload
 * @property string $status
 * @property Carbon|null $processed_at
 * @property string|null $error
 * @property Carbon|null $requeued_at
 * @property string|null $roster_id
 * @property int|null $roster_page
 * @property int|null $roster_pages
 * @property list<array{0: int, 1: string, 2: string, 3: string}>|null $row_index
 * @property string|null $events_digest
 * @property int|null $event_count
 * @property-read Install $install
 */
class Batch extends Model
{
    use HasUlids;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'payload' => 'array',
            'row_index' => 'array',
            'event_count' => 'integer',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'requeued_at' => 'datetime',
        ];
    }

    public function newUniqueId(): string
    {
        // A ULID turns into its string for strtolower either way; the cast says so.
        // @pest-mutate-ignore: RemoveStringCast
        return strtolower((string) Str::ulid());
    }

    /** Puts the batch on the queue to be processed. */
    public function queue(): void
    {
        match ($this->stream) {
            'events' => IngestBatch::dispatch($this->id),
            'sessions' => DiffSessionCensus::dispatch($this->id),
            'accounts' => SyncAccountRoster::dispatch($this->id),
            default => throw new LogicException('No job processes the "'.$this->stream.'" stream.'),
        };
    }

    /**
     * Accepted, and still holding what was sent: it goes once the batch is processed.
     *
     * @param  Builder<Batch>  $query
     */
    public function scopeUnprocessed(Builder $query): void
    {
        $query->whereNotNull('payload');
    }

    /**
     * Unprocessed for longer than a job and all its tries take, or failed, and not tried again within the hour.
     *
     * @param  Builder<Batch>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->unprocessed()
            ->where(fn (Builder $q): Builder => $q->where('status', 'failed')->orWhere('received_at', '<', now()->subMinutes(30)))
            ->where(fn (Builder $q): Builder => $q->whereNull('requeued_at')->orWhere('requeued_at', '<=', now()->subHour()));
    }

    /**
     * Unprocessed for so long that somebody should know.
     *
     * @param  Builder<Batch>  $query
     */
    public function scopeStuck(Builder $query): void
    {
        $query->unprocessed()->where('received_at', '<', now()->subHour());
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }
}
