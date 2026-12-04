<?php

namespace App\Livewire;

use App\Livewire\Concerns\ShowsSessions;
use App\Models\Event;
use App\Models\Signal;
use App\Models\Site;
use App\Services\SignalEngine;
use App\Support\AccountLists;
use App\Support\Scope;
use App\Support\Value;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One site (one blog of an install) on one page: health, who is logged in, logins, people seen from
 * several addresses, failed logins, account counts, and recent activity.
 *
 * The site in the URL is this page's scope. Every query goes through a Scope built for that site, so
 * each section means the same thing here as on its own page with the site picker set to this site.
 */
#[Layout('components.layouts.app')]
class SitePage extends Component
{
    use ShowsSessions;
    use WithPagination;

    /** @var list<int> days */
    public const PERIODS = [7, 30, 90];

    /** @var list<string> account lists counted in the summary, from AccountLists::LISTS */
    public const ACCOUNT_LISTS = ['admins', 'stale120', 'never', 'app_passwords'];

    #[Locked]
    public Site $site;

    // Locked: the browser may not set this directly; setDays() is the only way in.
    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    #[Locked]
    public int $days = 30;

    public function mount(Site $site): void
    {
        $this->site = $site;
    }

    public function setDays(int $days): void
    {
        if (in_array($days, self::PERIODS, true)) {
            $this->days = $days;
        }
    }

    public function render(): View
    {
        if (! in_array($this->days, self::PERIODS, true)) {
            $this->days = 30;
        }

        $scope = $this->siteScope();
        $since24h = now()->subDay();
        $sessions = $this->sessionQuery()->paginate(25);
        $multipleIps = $this->multipleIpSignals();

        return view('livewire.site', [
            'install' => $this->site->install,
            'silenceMinutes' => Value::int(config('rollcall.silence_minutes')),
            'scopeParam' => 'site:'.$this->site->id,
            'sessions' => $sessions,
            'signals' => $this->signalSummary($sessions),
            'events' => $this->expandedEvents(),
            'loginTotals' => $this->loginTotals($scope),
            'topPeople' => MostLogins::byPerson($this->days, $scope, 10),
            'multipleIps' => $multipleIps->groupBy('identity_id'),
            'scores' => SignalEngine::scores($multipleIps->pluck('identity_id')->all()),
            'failedTotal' => FailedLogins::base($since24h, $scope)->count(),
            'failedByUsername' => FailedLogins::byUsername($since24h, $scope, 5),
            'failedByIp' => FailedLogins::byIp($since24h, $scope, 5),
            'accountCounts' => collect(self::ACCOUNT_LISTS)->mapWithKeys(fn (string $list): array => [$list => AccountLists::get($list, $scope)->count()]),
            'accountLabels' => AccountLists::LISTS,
            'recent' => $scope->applyToEvents(Event::query()->with(['site', 'install', 'account.identity']))
                ->orderByDesc('occurred_at')->orderByDesc('id')->limit(25)->get(),
        ])->title($this->site->label());
    }

    /**
     * Sessions on this page follow the site, not the site picker.
     */
    protected function sessionScope(): Scope
    {
        return $this->siteScope();
    }

    private function siteScope(): Scope
    {
        return new Scope(installId: $this->site->install_id, siteId: $this->site->id, blogId: $this->site->blog_id);
    }

    /**
     * @return array{logins: int, people: int}
     */
    private function loginTotals(Scope $scope): array
    {
        $query = DB::table('events')
            ->where('events.event', 'login.success')
            ->where('events.occurred_at', '>=', now()->subDays($this->days))
            ->selectRaw('count(*) as logins, count(distinct events.account_id) as people');

        $row = $scope->applyToEvents($query)->first();

        return [
            // A count always returns its row, so neither fallback number is ever used.
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            'logins' => Value::int($row->logins ?? 0),
            // As above.
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            'people' => Value::int($row->people ?? 0),
        ];
    }

    /**
     * Open concurrent_ips and concurrent_agents signals for people with a role on this site.
     * Those signals are per person, not per install, so "on this site" means "has an account with
     * a role on this blog", the same rule the site picker uses for sessions.
     *
     * @return Collection<int, Signal>
     */
    private function multipleIpSignals(): Collection
    {
        $installId = $this->site->install_id;
        // The driver sends the number untyped, and the database reads it as text either way.
        // @pest-mutate-ignore: RemoveStringCast
        $blogId = (string) $this->site->blog_id;

        return Signal::query()
            ->with('identity')
            ->whereIn('kind', ['concurrent_ips', 'concurrent_agents'])
            ->whereNotNull('identity_id')
            ->open()
            ->recent()
            ->whereExists(fn (Builder $sub): Builder => $sub->selectRaw('1')
                ->from('accounts')
                ->whereColumn('accounts.identity_id', 'signals.identity_id')
                ->where('accounts.install_id', $installId)
                ->whereRaw('jsonb_exists(accounts.roles_by_blog, ?)', [$blogId]))
            ->orderByDesc('last_seen_at')
            ->get();
    }
}
