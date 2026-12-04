<?php

namespace App\Livewire;

use App\Livewire\Concerns\HandlesSignals;
use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Models\Signal;
use App\Services\SignalEngine;
use App\Support\Scope;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Section 4: people with concurrent_ips or concurrent_agents signals, their score, and the evidence.
 */
#[Layout('components.layouts.app')]
#[Title('Multiple IPs')]
class MultipleIps extends Component
{
    use HandlesSignals;
    use ReadsNullTextAsEmpty;

    public function render(): View
    {
        $query = Signal::query()->with(['identity'])->whereIn('kind', ['concurrent_ips', 'concurrent_agents'])->whereNotNull('identity_id')->open()->recent();
        Scope::current()->applyToSignals($query->getQuery());
        $signals = $query->orderByDesc('last_seen_at')->get();
        $scores = SignalEngine::scores($signals->pluck('identity_id')->all());

        return view('livewire.multiple-ips', [
            'people' => $signals->groupBy('identity_id')->sortByDesc(
                // Everyone listed has a score, summed from these same open signals, so the fallback is never used.
                // @pest-mutate-ignore: DecrementInteger, IncrementInteger
                fn ($group, $id) => $scores[$id] ?? 0,
            ),
            'scores' => $scores,
        ]);
    }
}
