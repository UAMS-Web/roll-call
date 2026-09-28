<?php

namespace App\Livewire\Concerns;

use App\Models\Event;
use App\Models\Session;
use App\Support\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Shared table behavior for Currently logged in and Active now: sorting and the per-row event stream.
 */
trait ShowsSessions
{
    public string $sort = 'last_seen_at';

    public ?int $expanded = null;

    /** @var list<string> */
    protected array $sortable = ['last_seen_at', 'login_at', 'user_login', 'ip_class'];

    public function sortBy(string $column): void
    {
        if (in_array($column, $this->sortable, true)) {
            $this->sort = $column;
            $this->resetPage();
        }
    }

    public function toggle(int $sessionId): void
    {
        $this->expanded = $this->expanded === $sessionId ? null : $sessionId;
    }

    /**
     * @return Builder<Session>
     */
    protected function sessionQuery(): Builder
    {
        $query = Session::query()
            ->open()
            ->with(['install.sites', 'account.identity']);

        Scope::current()->applyToSessions($query->getQuery());

        $direction = $this->sort === 'user_login' || $this->sort === 'ip_class' ? 'asc' : 'desc';

        return $query->orderByRaw($this->sort.' '.$direction.' nulls last')->orderByDesc('id');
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
