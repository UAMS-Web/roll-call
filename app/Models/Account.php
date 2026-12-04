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
 * @property string|null $display_name
 * @property Carbon|null $registered_at
 * @property int $app_password_count
 * @property Carbon|null $app_password_last_used_at
 * @property list<int>|null $unfiltered_html_blogs
 * @property string|null $last_roster_id
 * @property Carbon|null $roster_seen_at
 * @property bool $identity_locked
 * @property string|null $email_hash
 * @property array<int, list<string>>|null $roles_by_blog
 * @property bool $is_super_admin
 * @property Carbon|null $roles_as_of
 * @property array<int, string>|null $site_roles_as_of
 * @property Carbon|null $super_admin_as_of
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_login_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $deleted_in_wp_at
 * @property-read Install $install
 * @property-read Identity|null $identity
 */
class Account extends Model
{
    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    // Keep microseconds: the roster compares first_seen_at with its snapshot time.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'roles_by_blog' => 'array',
            'is_super_admin' => 'boolean',
            'first_seen_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'deleted_in_wp_at' => 'datetime',
            'registered_at' => 'datetime',
            'app_password_last_used_at' => 'datetime',
            'unfiltered_html_blogs' => 'array',
            'roster_seen_at' => 'datetime',
            'identity_locked' => 'boolean',
            'app_password_count' => 'integer',
            'roles_as_of' => 'datetime',
            'site_roles_as_of' => 'array',
            'super_admin_as_of' => 'datetime',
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
     * Blog IDs where the account holds any role.
     *
     * @return list<int>
     */
    public function blogsWithRoles(): array
    {
        return array_map(intval(...), array_keys(array_filter($this->roles_by_blog ?? [])));
    }

    /** Whether something later than the time given already says what the account's roles on a site are. */
    public function siteRolesNewerThan(int $blogId, Carbon $time): bool
    {
        $site = $this->site_roles_as_of[$blogId] ?? null;

        return $this->roles_as_of?->gt($time) || ($site !== null && Carbon::parse($site)->gt($time));
    }

    public function isAdministratorAnywhere(): bool
    {
        foreach ($this->roles_by_blog ?? [] as $roles) {
            if (in_array('administrator', $roles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function rolesFor(int $blogId): array
    {
        return $this->roles_by_blog[$blogId] ?? [];
    }
}
