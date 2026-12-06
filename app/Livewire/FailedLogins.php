<?php

namespace App\Livewire;

use App\Livewire\Concerns\BlocksAddresses;
use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Support\Scope;
use App\Support\Value;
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
    use ReadsNullTextAsEmpty;

    // The coverage run does not credit this line to the test that pins it; LivewirePinsTest asserts the values.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    /** @var array<string, int> hours */
    public const PERIODS = ['24h' => 24, '7d' => 168, '30d' => 720];

    use BlocksAddresses;

    #[Url]
    public string $period = '24h';

    public function block(string $ipHash): void
    {
        $ip = DB::table('events')->where('event', 'login.failed')->where('ip_hash', $ipHash)->whereNotNull('ip')->orderByDesc('occurred_at')->value('ip');
        $this->blockAddress($ip === null ? null : Value::string($ip), 'Failed-login source, blocked from the Failed logins page');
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

        $scope = Scope::current();

        return view('livewire.failed-logins', [
            'byUsername' => self::byUsername($since, $scope),
            'byIp' => self::byIp($since, $scope),
            'timeline' => $this->timeline($since, $scope),
            'total' => self::base($since, $scope)->count(),
        ]);
    }

    /**
     * Failed logins since a time, in a scope. The by-username and by-IP views are also used by the site page.
     */
    public static function base(Carbon $since, Scope $scope): Builder
    {
        $query = DB::table('events')
            ->where('events.event', 'login.failed')
            ->where('events.occurred_at', '>=', $since);

        return $scope->applyToEvents($query);
    }

    /**
     * @return Collection<int, \stdClass>
     */
    public static function byUsername(Carbon $since, Scope $scope, int $limit = 25): Collection
    {
        return self::base($since, $scope)
            ->selectRaw("coalesce(nullif(meta->>'username', ''), '(blank)') as username,
                bool_or(coalesce((meta->>'username_exists')::boolean, false)) as account_exists,
                count(*) as attempts,
                count(distinct ip_hash) as distinct_ips,
                count(distinct install_id) as installs,
                max(occurred_at) as last_attempt")
            ->groupByRaw("coalesce(nullif(meta->>'username', ''), '(blank)')")
            ->orderByDesc('attempts')
            ->limit($limit)
            ->get();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    public static function byIp(Carbon $since, Scope $scope, int $limit = 25): Collection
    {
        return self::base($since, $scope)
            ->selectRaw("ip_hash, max(ip) as ip, max(ip_class) as ip_class,
                count(*) as attempts,
                count(distinct coalesce(meta->>'username', '')) as usernames,
                count(distinct install_id) as installs,
                min(occurred_at) as first_attempt,
                max(occurred_at) as last_attempt")
            ->groupBy('ip_hash')
            ->orderByDesc('attempts')
            ->limit($limit)
            ->get();
    }

    /**
     * Hourly buckets for 24 hours, daily buckets for longer periods, in display time.
     *
     * @return array{points: list<array{label: string, value: int}>, max: int}
     */
    private function timeline(Carbon $since, Scope $scope): array
    {
        $tz = Value::string(config('rollcall.display_timezone'));
        $unit = $this->period === '24h' ? 'hour' : 'day';

        $counts = self::base($since, $scope)
            ->selectRaw("date_trunc('$unit', occurred_at at time zone 'UTC' at time zone ?) as bucket, count(*) as n", [$tz])
            ->groupBy('bucket')
            ->pluck('n', 'bucket')
            ->mapWithKeys(fn ($n, $bucket): array => [Carbon::parse(Value::string($bucket))->format($unit === 'hour' ? 'Y-m-d H' : 'Y-m-d') => Value::int($n)]);

        $points = [];
        $cursor = $since->copy()->setTimezone($tz);
        $cursor = $unit === 'hour' ? $cursor->startOfHour() : $cursor->startOfDay();

        $end = now()->setTimezone($tz);
        while ($cursor->lte($end)) {
            $key = $cursor->format($unit === 'hour' ? 'Y-m-d H' : 'Y-m-d');
            $points[] = ['label' => $cursor->format($unit === 'hour' ? 'g a' : 'M j'), 'value' => $counts[$key] ?? 0];
            $unit === 'hour' ? $cursor->addHour() : $cursor->addDay();
        }

        return ['points' => $points, 'max' => max(1, ...array_column($points, 'value'))];
    }
}
