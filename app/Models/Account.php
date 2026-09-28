<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $install_id
 * @property int $wp_user_id
 * @property int|null $identity_id
 * @property string|null $user_login
 * @property string|null $email_hash
 * @property array<int, list<string>>|null $roles_by_blog
 * @property bool $is_super_admin
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_login_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $deleted_in_wp_at
 * @property-read Install $install
 * @property-read Identity|null $identity
 */
class Account extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'roles_by_blog' => 'array',
            'is_super_admin' => 'boolean',
            'first_seen_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'deleted_in_wp_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }

    /** @return BelongsTo<Identity, $this> */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    /**
     * @return list<string>
     */
    public function rolesFor(int $blogId): array
    {
        return $this->roles_by_blog[$blogId] ?? [];
    }
}
