<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An alert: one row for each, so each is sent once, and kept until every channel has it.
 *
 * @property int $id
 * @property string $dedupe_key
 * @property string $kind
 * @property int|null $signal_id
 * @property string $subject
 * @property list<string> $channels the channels it reached
 * @property list<string> $pending the channels it has yet to reach
 * @property string|null $body kept only while a channel is pending
 * @property int $attempts
 * @property Carbon $sent_at when it last reached a channel, or was raised if it has reached none
 * @property-read Signal|null $signal
 */
class AlertNotification extends Model
{
    /** An alert that cannot be sent is tried again for this many days. */
    public const RETRY_DAYS = 7;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    public $timestamps = false;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['channels' => 'array', 'pending' => 'array', 'sent_at' => 'datetime'];
    }

    /**
     * Not yet sent to every channel, and still being tried.
     *
     * @param  Builder<AlertNotification>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereJsonLength('pending', '>', 0)->where('sent_at', '>=', now()->subDays(self::RETRY_DAYS));
    }

    /** @return BelongsTo<Signal, $this> */
    public function signal(): BelongsTo
    {
        return $this->belongsTo(Signal::class);
    }
}
