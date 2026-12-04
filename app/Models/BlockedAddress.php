<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $cidr
 * @property int|null $install_id
 * @property string $reason
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $expires_at
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property-read Install|null $install
 * @property-read User|null $creator
 * @property-read User|null $remover
 */
class BlockedAddress extends Model
{
    public const UPDATED_AT = null;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'expires_at' => 'datetime', 'removed_at' => 'datetime'];
    }

    /**
     * Not removed and not expired.
     *
     * @param  Builder<BlockedAddress>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('removed_at')->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->removed_at === null && $this->expires_at->isFuture();
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }
}
