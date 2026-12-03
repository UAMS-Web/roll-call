<?php

namespace App\Livewire;

use App\Livewire\Concerns\ShowsSessions;
use App\Models\ActivitySample;
use App\Support\Scope;
use App\Support\Value;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Section 2: open sessions whose user was active in the last few minutes, plus a 24-hour sparkline.
 */
#[Layout('components.layouts.app')]
#[Title('Active now')]
class ActiveNow extends Component
{
    use ShowsSessions;
    use WithPagination;

    public function render(): View
    {
        $minutes = Value::int(config('rollcall.active_minutes'));

        return view('livewire.sessions', [
            'heading' => 'Active now',
            'intro' => "Open sessions whose user touched wp-admin or Heartbeat in the last {$minutes} minutes.",
            'sessions' => $sessions = $this->sessionQuery()->where('last_seen_at', '>=', now()->subMinutes($minutes))->paginate(50),
            'signals' => $this->signalSummary($sessions),
            'events' => $this->expandedEvents(),
            'sparkline' => $this->sparkline(),
        ]);
    }

    /**
     * Active users per 15-minute bucket over the last 24 hours: the highest sample per install in
     * each bucket, summed across installs.
     *
     * @return array{points: list<array{at: Carbon, value: int}>, max: int}
     */
    public function sparkline(): array
    {
        $bucket = 900;
        $start = now()->subDay()->startOfHour();

        $query = ActivitySample::query()
            ->where('sampled_at', '>=', $start)
            ->selectRaw('install_id, floor(extract(epoch from sampled_at) / ?)::bigint as bucket, max(active_5m) as active', [$bucket])
            ->groupBy('install_id', 'bucket');
        Scope::current()->applyToInstalls($query->getQuery(), 'install_id');

        $sums = DB::query()->fromSub($query, 'per_install')
            ->selectRaw('bucket, sum(active) as active')
            ->groupBy('bucket')
            ->pluck('active', 'bucket');

        $points = [];
        $first = intdiv($start->getTimestamp(), $bucket);
        $last = intdiv(now()->getTimestamp(), $bucket);
        for ($b = $first; $b <= $last; $b++) {
            $points[] = ['at' => Carbon::createFromTimestamp($b * $bucket), 'value' => Value::int($sums[$b] ?? 0)];
        }

        return ['points' => $points, 'max' => max(1, ...array_column($points, 'value'))];
    }
}
