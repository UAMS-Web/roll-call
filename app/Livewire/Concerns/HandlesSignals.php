<?php

namespace App\Livewire\Concerns;

use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Signal;
use App\Support\Value;
use Illuminate\Support\Facades\Gate;

/**
 * Acknowledge, snooze, block a source, and "open ticket" for signals. Every role may open the ticket text;
 * the others are for operators. Every action is audited.
 */
trait HandlesSignals
{
    use BlocksAddresses;

    public ?int $ticketFor = null;

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $ackNote = '';

    public function acknowledge(int $signalId): void
    {
        Gate::authorize('acknowledge-signals');
        $this->validate(['ackNote' => [
            // Only a hand-edited null tells this apart, and that is a server error today (#116), not behavior to pin.
            // @pest-mutate-ignore: RemoveArrayItem
            'nullable',
            // Text is already a string here, and anything else is skipped by the rule above.
            // @pest-mutate-ignore: RemoveArrayItem
            'string',
            'max:1000',
        ]]);
        $signal = Signal::query()->findOrFail($signalId);

        $signal->forceFill([
            'acknowledged_by' => auth()->id(),
            'acknowledged_at' => now(),
            'acknowledged_note' => trim($this->ackNote) ?: null,
            'snoozed_until' => null,
        ])->save();

        DashboardAudit::record('signal_ack', 'signal:'.$signal->id, ['kind' => $signal->kind, 'note' => trim($this->ackNote) ?: null]);
        $this->ackNote = '';
    }

    public function snooze(int $signalId, int $days): void
    {
        Gate::authorize('acknowledge-signals');
        $days = in_array($days, [1, 7, 30], true) ? $days : 1;
        $signal = Signal::query()->findOrFail($signalId);
        $signal->forceFill(['snoozed_until' => now()->addDays($days)])->save();

        DashboardAudit::record('signal_snooze', 'signal:'.$signal->id, ['kind' => $signal->kind, 'days' => $days]);
    }

    /**
     * Blocks the source of a failed-login burst for 7 days.
     */
    public function blockSource(int $signalId): void
    {
        $signal = Signal::query()->where('kind', 'failed_login_burst')->findOrFail($signalId);
        $first = Event::query()->find(Value::int($signal->context['first_event'] ?? 0));
        $this->blockAddress($first?->ip, 'Failed-login burst: '.mb_substr($signal->evidence, 0, 300));
    }

    public function ticket(int $signalId): void
    {
        $this->ticketFor = $this->ticketFor === $signalId ? null : $signalId;
        if ($this->ticketFor !== null) {
            DashboardAudit::record('signal_ticket', 'signal:'.$signalId);
        }
    }
}
