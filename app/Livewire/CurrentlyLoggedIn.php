<?php

namespace App\Livewire;

use App\Livewire\Concerns\ShowsSessions;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Section 1: every open WordPress session, from the census.
 */
#[Layout('components.layouts.app')]
#[Title('Currently logged in')]
class CurrentlyLoggedIn extends Component
{
    use ShowsSessions;
    use WithPagination;

    public function render(): View
    {
        return view('livewire.sessions', [
            'heading' => 'Currently logged in',
            'intro' => "Every open WordPress session, straight from each install's session store. Sorted by last active.",
            'sessions' => $sessions = $this->sessionQuery()->paginate(50),
            'signals' => $this->signalSummary($sessions),
            'events' => $this->expandedEvents(),
            'sparkline' => null,
        ]);
    }
}
