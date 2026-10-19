<?php

namespace App\Support;

use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Install;
use App\Models\Signal;
use Illuminate\Support\Facades\DB;

/**
 * Content of the daily and weekly digests (SPEC section 9). Used by the email and the Reports preview.
 */
class Digest
{
    /**
     * @return array<string, mixed>
     */
    public static function build(string $type): array
    {
        return $type === 'weekly' ? self::weekly() : self::daily();
    }

    /**
     * @return array<string, mixed>
     */
    private static function daily(): array
    {
        $since = now()->subDay();

        return [
            'type' => 'daily',
            'title' => 'Roll Call daily digest',
            'period' => 'the last 24 hours',
            'signals' => Signal::query()->with(['identity', 'install'])->where('first_seen_at', '>=', $since)->orderByDesc('weight')->orderByDesc('first_seen_at')->limit(50)->get(),
            'failedSources' => DB::table('events')->where('event', 'login.failed')->where('occurred_at', '>=', $since)->whereNotNull('ip_hash')
                ->selectRaw("ip_hash, max(ip_class) as ip_class, max(geo_city) as city, count(*) as attempts, count(distinct coalesce(meta->>'username', '')) as usernames")
                ->groupBy('ip_hash')->orderByDesc('attempts')->limit(10)->get(),
            'newlyStale' => Account::query()->with('install')->whereNull('deleted_in_wp_at')
                ->whereBetween('last_login_at', [now()->subDays(121), now()->subDays(120)])->orderBy('user_login')->get(),
            'installProblems' => Install::query()->active()->get()->filter(fn (Install $i): bool => $i->isSilent() || $i->last_error !== null)->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function weekly(): array
    {
        $since = now()->subDays(7);

        return [
            'type' => 'weekly',
            'title' => 'Roll Call weekly digest',
            'period' => 'the last 7 days',
            'mostLogins' => DB::table('events')->join('accounts', 'accounts.id', '=', 'events.account_id')->leftJoin('identities', 'identities.id', '=', 'accounts.identity_id')
                ->where('events.event', 'login.success')->where('events.occurred_at', '>=', $since)
                ->selectRaw('max(coalesce(identities.display_name, accounts.user_login)) as person, count(*) as logins, count(distinct events.ip_hash) as ips, count(distinct events.user_agent) as browsers')
                ->groupByRaw('coalesce(accounts.identity_id, -accounts.id)')->orderByDesc('logins')->limit(10)->get(),
            'sharing' => Signal::query()->with('identity')->whereIn('kind', ['concurrent_ips', 'concurrent_agents'])->where('last_seen_at', '>=', $since)->orderByDesc('weight')->limit(20)->get(),
            'roleChanges' => Event::query()->with('install')->whereIn('event', ['user.role_changed', 'user.added_to_site', 'user.removed_from_site', 'superadmin.granted', 'superadmin.revoked', 'user.created', 'user.deleted'])
                ->where('occurred_at', '>=', $since)->orderByDesc('occurred_at')->limit(30)->get(),
            'exports' => DashboardAudit::query()->where('action', 'export')->where('occurred_at', '>=', $since)->count(),
        ];
    }
}
