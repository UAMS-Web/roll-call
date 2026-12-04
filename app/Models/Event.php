<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only. The model refuses updates and deletes; the database trigger backs that up.
 *
 * @property int $id
 * @property string $event_uuid
 * @property int $install_id
 * @property int $site_id
 * @property string $batch_id
 * @property int|null $account_id
 * @property string $event
 * @property string $event_class
 * @property Carbon $occurred_at
 * @property Carbon $received_at
 * @property int|null $wp_user_id
 * @property string|null $user_login
 * @property string|null $user_email_hash
 * @property list<string>|null $roles
 * @property string|null $ip
 * @property string|null $ip_hash
 * @property string $ip_class
 * @property string|null $user_agent
 * @property string|null $ua_family
 * @property string|null $ua_os
 * @property string|null $request_id
 * @property int|null $actor_id
 * @property string|null $object_type
 * @property string|null $object_id
 * @property string|null $object_label
 * @property array<string, mixed>|null $meta
 * @property string|null $geo_country
 * @property string|null $geo_region
 * @property string|null $geo_city
 * @property string|null $geo_lat
 * @property string|null $geo_lon
 * @property int|null $asn
 * @property string|null $asn_org
 * @property int|null $batch_position
 * @property string|null $row_hash
 * @property-read Install $install
 * @property-read Site $site
 * @property-read Account|null $account
 */
class Event extends Model
{
    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    public $timestamps = false;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'received_at' => 'datetime',
            'roles' => 'array',
            'meta' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Events are append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('Events are append-only.');
        });
    }

    public static function classFor(string $event): string
    {
        $prefix = strstr($event, '.', true) ?: $event;

        return match ($prefix) {
            'login', 'logout', 'auth', 'password', 'app_password', 'session' => 'authentication',
            'user', 'superadmin' => 'identity',
            'post', 'media', 'term', 'menu' => 'content',
            // rollcall.* is the agent reporting on itself (rollcall.classes_changed), and is always collected.
            'plugin', 'theme', 'core', 'file', 'option', 'cron', 'rollcall' => 'platform',
            default => 'integration',
        };
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
