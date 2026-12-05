<?php

namespace App\Livewire;

use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Support\Scope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Section 3: login leaderboard by person and by site, with distinct IP and user agent counts.
 * A high count with many IPs is the account-sharing pattern.
 */
#[Layout('components.layouts.app')]
#[Title('Most logins')]
class MostLogins extends Component
{
    use ReadsNullTextAsEmpty;

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    #[Url]
    public int $days = 7;

    #[Url]
    public string $by = 'person';

    public function setDays(int $days): void
    {
        // Anything else is 7, which therefore needs no place in the list.
        $this->days = in_array($days, [30, 90], true) ? $days : 7;
    }

    public function setBy(string $by): void
    {
        $this->by = $by === 'site' ? 'site' : 'person';
    }

    public function render(): View
    {
        if (! in_array($this->days, [30, 90], true)) {
            $this->days = 7;
        }

        return view('livewire.most-logins', [
            'rows' => $this->by === 'site' ? $this->bySite() : self::byPerson($this->days, Scope::current()),
        ]);
    }

    /**
     * Login leaderboard by person. Also used by the site page with that site's scope.
     *
     * @return Collection<int, \stdClass>
     */
    public static function byPerson(int $days, Scope $scope, int $limit = 50): Collection
    {
        $query = DB::table('events')
            ->join('accounts', 'accounts.id', '=', 'events.account_id')
            ->leftJoin('identities', 'identities.id', '=', 'accounts.identity_id')
            ->where('events.event', 'login.success')
            ->where('events.occurred_at', '>=', now()->subDays($days))
            ->selectRaw("coalesce(accounts.identity_id, -accounts.id) as person_key,
                max(coalesce(identities.display_name, accounts.user_login)) as person,
                string_agg(distinct accounts.user_login, ', ') as logins,
                count(*) as logins_count,
                count(distinct events.ip_hash) as distinct_ips,
                count(distinct events.user_agent) as distinct_uas,
                count(distinct events.site_id) as sites,
                max(events.occurred_at) as last_login")
            ->groupBy('person_key')
            ->orderByDesc('logins_count')
            ->limit($limit);

        $scope->applyToEvents($query);

        return $query->get();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function bySite(): Collection
    {
        $query = DB::table('events')
            ->join('sites', 'sites.id', '=', 'events.site_id')
            ->join('installs', 'installs.id', '=', 'events.install_id')
            ->where('events.event', 'login.success')
            ->where('events.occurred_at', '>=', now()->subDays($this->days))
            ->selectRaw("events.site_id,
                max(installs.name) as install,
                max(coalesce(sites.name, sites.url, 'blog ' || sites.blog_id)) as site,
                count(*) as logins_count,
                count(distinct events.account_id) as people,
                count(distinct events.ip_hash) as distinct_ips,
                count(distinct events.user_agent) as distinct_uas,
                max(events.occurred_at) as last_login")
            ->groupBy('events.site_id')
            ->orderByDesc('logins_count')
            ->limit(50);

        Scope::current()->applyToEvents($query);

        return $query->get();
    }
}
