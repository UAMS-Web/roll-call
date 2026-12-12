<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A WordPress login session as seen by the census. Not Laravel's HTTP session.
 *
 * @property int $id
 * @property int $install_id
 * @property int|null $account_id
 * @property string $token_hash
 * @property string|null $user_login
 * @property string|null $ip
 * @property string|null $ip_hash
 * @property string $ip_class
 * @property string|null $user_agent
 * @property string|null $ua_family
 * @property string|null $ua_os
 * @property Carbon|null $login_at
 * @property Carbon|null $expires_at
 * @property Carbon $first_seen_at
 * @property Carbon|null $last_seen_at
 * @property Carbon $last_census_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 * @property int|null $login_event_id
 * @property string|null $geo_country
 * @property string|null $geo_region
 * @property string|null $geo_city
 * @property string|null $geo_lat
 * @property string|null $geo_lon
 * @property int|null $asn
 * @property string|null $asn_org
 * @property-read Install $install
 * @property-read Account|null $account
 */
class Session extends Model
{
    protected $table = 'sessions';

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'login_at' => 'datetime',
            'expires_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_census_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * Sessions not yet ended, at installs the hub still accepts. A disabled install sends no census,
     * so its sessions would otherwise stay open, and listed as logged in, for good.
     *
     * @param  Builder<Session>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('sessions.ended_at')
            ->whereIn('sessions.install_id', Install::query()->active()->select('id'));
    }

    /**
     * @param  Builder<Session>  $query
     */
    public function scopeActiveWithin(Builder $query, int $minutes): void
    {
        $query->whereNull('ended_at')->where('last_seen_at', '>=', now()->subMinutes($minutes));
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
