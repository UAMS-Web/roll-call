<?php

namespace App\Livewire;

use App\Models\Batch;
use App\Models\Install;
use App\Support\Scope;
use App\Support\Value;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Section 10: one card per install. Red when no health ping has arrived for 15 minutes.
 */
#[Layout('components.layouts.app')]
#[Title('Site health')]
class SiteHealth extends Component
{
    public function render(): View
    {
        $query = Install::query()->withCount('sites')->with(['sites' => fn (Relation $q): Relation => $q->orderBy('blog_id')])->orderBy('name');
        Scope::current()->applyToInstalls($query->getQuery());
        $installs = $query->get();

        $perHour = DB::table('events')
            ->where('received_at', '>=', now()->subDay())
            ->whereIn('install_id', $installs->pluck('id'))
            ->selectRaw('install_id, count(*) as n')
            ->groupBy('install_id')
            ->pluck('n', 'install_id');

        $lastHour = DB::table('events')
            ->where('received_at', '>=', now()->subHour())
            ->whereIn('install_id', $installs->pluck('id'))
            ->selectRaw('install_id, count(*) as n')
            ->groupBy('install_id')
            ->pluck('n', 'install_id');

        $stuck = Batch::query()->stuck()
            ->whereIn('install_id', $installs->pluck('id'))
            ->selectRaw('install_id, count(*) as n, min(received_at) as oldest')
            ->groupBy('install_id')
            ->get()
            ->keyBy('install_id');

        return view('livewire.site-health', [
            'installs' => $installs,
            'perHour' => $perHour,
            'lastHour' => $lastHour,
            'stuck' => $stuck,
            'silenceMinutes' => Value::int(config('rollcall.silence_minutes')),
        ]);
    }
}
