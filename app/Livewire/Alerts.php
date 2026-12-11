<?php

namespace App\Livewire;

use App\Livewire\Concerns\HandlesSignals;
use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Models\Signal;
use App\Support\Scope;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Section 5: open signals above the alert weight, newest first, until an operator deals with them.
 */
#[Layout('components.layouts.app')]
#[Title('Alerts')]
class Alerts extends Component
{
    use HandlesSignals;
    use ReadsNullTextAsEmpty;
    use WithPagination;

    #[Url]
    public string $show = 'open';

    public function render(): View
    {
        $query = Signal::query()->with(['identity', 'install', 'acknowledger'])->alertable();
        Scope::current()->applyToSignals($query->getQuery());

        match ($this->show) {
            'acknowledged' => $query->whereNotNull('acknowledged_at'),
            'snoozed' => $query->whereNull('acknowledged_at')->where('snoozed_until', '>', now()),
            default => $query->open(),
        };

        return view('livewire.alerts', [
            'signals' => $query->orderByDesc('last_seen_at')->orderByDesc('id')->paginate(50),
        ]);
    }
}
