<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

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
        ];
    }

    public function newUniqueId(): string
    {
        // A ULID turns into its string for strtolower either way; the cast says so.
        // @pest-mutate-ignore: RemoveStringCast
        return strtolower((string) Str::ulid());
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }
}
