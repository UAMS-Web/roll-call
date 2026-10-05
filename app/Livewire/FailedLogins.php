<?php

namespace App\Livewire;

use App\Livewire\Concerns\BlocksAddresses;
use App\Support\Scope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Section 6: failed logins by username tried, by source IP, and over time.
 */
#[Layout('components.layouts.app')]
#[Title('Failed logins')]
class FailedLogins extends Component
{
    /** @var array<string, int> hours */
    public const PERIODS = ['24h' => 24, '7d' => 168, '30d' => 720];

    use BlocksAddresses;

    #[Url]
    public string $period = '24h';

    public function block(string $ipHash): void
    {
        $ip = DB::table('events')->where('event', 'login.failed')->where('ip_hash', $ipHash)->whereNotNull('ip')->orderByDesc('occurred_at')->value('ip');
        $this->blockAddress($ip === null ? null : (string) $ip, 'Failed-login source, blocked from the Failed logins page');
    }

    public function setPeriod(string $period): void
    {
        $this->period = array_key_exists($period, self::PERIODS) ? $period : '24h';
    }

    public function render(): View
    {
        if (! array_key_exists($this->period, self::PERIODS)) {
            $this->period = '24h';
        }

        $since = now()->subHours(self::PERIODS[$this->period]);

        return view('livewire.failed-logins', [
            'byUsername' => $this->byUsername($since),
            'byIp' => $this->byIp($since),
            'timeline' => $this->timeline($since),
            'total' => $this->base($since)->count(),
        ]);
    }

    private function base(Carbon $since): Builder
    {
        $query = DB::table('events')
            ->where('events.event', 'login.failed')
            ->where('events.occurred_at', '>=', $since);

        return Scope::current()->applyToEvents($query);
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function byUsername(Carbon $since): Collection
    {
        return $this->base($since)
            ->selectRaw("coalesce(nullif(meta->>'username', ''), '(blank)') as username,
                bool_or(coalesce((meta->>'username_exists')::boolean, false)) as account_exists,
                count(*) as attempts,
                count(distinct ip_hash) as distinct_ips,
                count(distinct install_id) as installs,
                max(occurred_at) as last_attempt")
            ->groupByRaw("coalesce(nullif(meta->>'username', ''), '(blank)')")
            ->orderByDesc('attempts')
            ->limit(25)
            ->get();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function byIp(Carbon $since): Collection
    {
        return $this->base($since)
            ->selectRaw("ip_hash, max(ip) as ip, max(ip_class) as ip_class,
                count(*) as attempts,
                count(distinct coalesce(meta->>'username', '')) as usernames,
                count(distinct install_id) as installs,
                min(occurred_at) as first_attempt,
                max(occurred_at) as last_attempt")
            ->groupBy('ip_hash')
            ->orderByDesc('attempts')
            ->limit(25)
            ->get();
    }

    /**
     * Hourly buckets for 24 hours, daily buckets for longer periods, in display time.
     *
     * @return array{points: list<array{label: string, value: int}>, max: int}
     */
    private function timeline(Carbon $since): array
    {
        $tz = (string) config('rollcall.display_timezone');
        $unit = $this->period === '24h' ? 'hour' : 'day';

        $counts = $this->base($since)
            ->selectRaw("date_trunc('$unit', occurred_at at time zone 'UTC' at time zone ?) as bucket, count(*) as n", [$tz])
            ->groupBy('bucket')
            ->pluck('n', 'bucket')
            ->mapWithKeys(fn ($n, $bucket): array => [Carbon::parse((string) $bucket)->format($unit === 'hour' ? 'Y-m-d H' : 'Y-m-d') => (int) $n]);

        $points = [];
        $cursor = $since->copy()->setTimezone($tz);
        $cursor = $unit === 'hour' ? $cursor->startOfHour() : $cursor->startOfDay();

        $end = now()->setTimezone($tz);
        while ($cursor->lte($end)) {
            $key = $cursor->format($unit === 'hour' ? 'Y-m-d H' : 'Y-m-d');
            $points[] = ['label' => $cursor->format($unit === 'hour' ? 'g a' : 'M j'), 'value' => (int) ($counts[$key] ?? 0)];
            $unit === 'hour' ? $cursor->addHour() : $cursor->addDay();
        }

        return ['points' => $points, 'max' => max(1, ...array_column($points, 'value'))];
    }
}
