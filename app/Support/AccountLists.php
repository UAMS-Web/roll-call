<?php

namespace App\Support;

use App\Models\Account;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Accounts section's lists (SPEC section 6.7), shared by the page and the CSV export.
 * Accounts WordPress no longer has (deleted_in_wp_at) are left out of every list.
 */
class AccountLists
{
    /** @var array<string, string> */
    public const LISTS = [
        'never' => 'Never logged in',
        'stale120' => 'No login in 120 days',
        'stale180' => 'No login in 180 days',
        'admins' => 'Administrators',
        'unfiltered' => 'Can post unfiltered HTML (not administrators)',
        'app_passwords' => 'Application passwords outstanding',
        'multi_site' => 'People on 3 or more sites',
        'super_admins' => 'Super admins',
    ];

    /**
     * @return Collection<int, Account>
     */
    public static function get(string $list, Scope $scope): Collection
    {
        $query = self::base($scope);

        $accounts = match ($list) {
            'never' => $query->whereNull('last_login_at')->orderBy('registered_at')->get(),
            'stale120' => $query->where('last_login_at', '<', now()->subDays(120))->orderBy('last_login_at')->get(),
            'stale180' => $query->where('last_login_at', '<', now()->subDays(180))->orderBy('last_login_at')->get(),
            'admins' => $query->whereRaw("exists (select 1 from jsonb_each(accounts.roles_by_blog) r where jsonb_exists(r.value, 'administrator'))")->orderBy('user_login')->get(),
            'unfiltered' => $query->whereRaw("jsonb_array_length(coalesce(accounts.unfiltered_html_blogs, '[]'::jsonb)) > 0")->where('is_super_admin', false)->orderBy('user_login')->get()
                ->filter(fn (Account $a) => collect($a->unfiltered_html_blogs ?? [])->contains(fn (int $blog): bool => ! in_array('administrator', $a->rolesFor($blog), true)))
                ->values(),
            'app_passwords' => $query->where('app_password_count', '>', 0)->orderByDesc('app_password_last_used_at')->get(),
            'multi_site' => self::multiSite($query),
            'super_admins' => $query->where('is_super_admin', true)->orderBy('user_login')->get(),
            default => (new Account)->newCollection(),
        };

        // A site scope keeps accounts with a role on that blog.
        if ($scope->blogId !== null) {
            return $accounts->filter(fn (Account $a): bool => $a->rolesFor($scope->blogId) !== [])->values();
        }

        return $accounts;
    }

    /**
     * @return Builder<Account>
     */
    private static function base(Scope $scope): Builder
    {
        $query = Account::query()->with(['install', 'identity'])->whereNull('deleted_in_wp_at');
        $scope->applyToInstalls($query->getQuery(), 'accounts.install_id');

        return $query;
    }

    /**
     * Accounts of people who hold a role on 3 or more sites, counting every install.
     *
     * @param  Builder<Account>  $query
     * @return Collection<int, Account>
     */
    private static function multiSite(Builder $query): Collection
    {
        $all = Account::query()->whereNull('deleted_in_wp_at')->whereNotNull('identity_id')->get([
            // The key is not read here: it is selected so each row is a whole model identity.
            // @pest-mutate-ignore: RemoveArrayItem
            'id',
            'identity_id',
            'roles_by_blog',
        ]);
        $sitesPerIdentity = $all->groupBy('identity_id')->map(fn ($group) => $group->sum(fn (Account $a): int => count($a->blogsWithRoles())));
        $ids = $sitesPerIdentity->filter(fn ($n): bool => $n >= 3)->keys()->all();

        return $query->whereIn('identity_id', $ids)->orderBy('identity_id')->orderBy('install_id')->get();
    }
}
