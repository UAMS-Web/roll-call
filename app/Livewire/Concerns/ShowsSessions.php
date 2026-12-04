<?php

namespace App\Livewire\Concerns;

use App\Models\Event;
use App\Models\Session;
use App\Models\Signal;
use App\Support\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;

/**
 * Shared table behavior for Currently logged in and Active now: sorting and the per-row event stream.
 */
trait ShowsSessions
{
    // Locked: the browser may not set this directly; sortBy() is the only way in.
    #[Locked]
    public string $sort = 'last_seen_at';

    public ?int $expanded = null;

    public function sortBy(string $column): void
    {
        if (in_array($column, ['last_seen_at', 'login_at', 'user_login', 'ip_class'], true)) {
            $this->sort = $column;
            $this->resetPage();
        }
    }

    public function toggle(int $sessionId): void
    {
        $this->expanded = $this->expanded === $sessionId ? null : $sessionId;
    }

    /**
     * The scope the table is filtered by: the site picker, unless a page (the site page) fixes its own.
     */
    protected function sessionScope(): Scope
    {
        return Scope::current();
    }

    /**
     * @return Builder<Session>
     */
    protected function sessionQuery(): Builder
    {
        $query = Session::query()
            ->open()
            ->with(['install.sites', 'account.identity']);

        $this->sessionScope()->applyToSessions($query->getQuery());

        // Fixed SQL per allowed column, so nothing from the browser reaches the query text.
        $order = match ($this->sort) {
            'login_at' => 'sessions.login_at desc nulls last',
            'user_login' => 'sessions.user_login asc nulls last',
            'ip_class' => 'sessions.ip_class asc nulls last',
            default => 'sessions.last_seen_at desc nulls last',
        };

        return $query->orderByRaw($order)->orderByDesc('id');
    }

    /**
     * Score and open signal labels per person for the sessions on this page.
     *
     * @param  iterable<Session>  $sessions
     * @return array<int, array{score: int, labels: list<string>}>
     */
    protected function signalSummary(iterable $sessions): array
    {
        $ids = [];
        foreach ($sessions as $s) {
            if ($s->account?->identity_id) {
                $ids[] = $s->account->identity_id;
            }
        }

        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (Signal::query()->open()->recent()->whereIn('identity_id', array_unique($ids))->orderByDesc('weight')->get() as $signal) {
            if ($signal->identity_id === null) {
                // The query asks for these people only, so no row is without one and this is never reached.
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $row = $out[$signal->identity_id] ?? ['score' => 0, 'labels' => []];
            $row['score'] += $signal->weight;
            if (! in_array($signal->label(), $row['labels'], true)) {
                $row['labels'][] = $signal->label();
            }

            $out[$signal->identity_id] = $row;
        }

        return $out;
    }

    /**
     * Events for the expanded session: same install and WordPress user, from login until it ended.
     *
     * @return Collection<int, Event>
     */
    protected function expandedEvents(): Collection
    {
        if ($this->expanded === null) {
            return new Collection;
        }

        $session = Session::query()->with('account')->find($this->expanded);

        if ($session === null || $session->account === null) {
            return new Collection;
        }

        $from = ($session->login_at ?? $session->first_seen_at)->copy()->subMinute();

        return Event::query()
            ->with('site')
            ->where('install_id', $session->install_id)
            ->where('wp_user_id', $session->account->wp_user_id)
            ->where('occurred_at', '>=', $from)
            ->when($session->ended_at, fn ($q, $end) => $q->where('occurred_at', '<=', $end->copy()->addMinute()))
            ->orderByDesc('occurred_at')
            ->limit(50)
            ->get();
    }
}
