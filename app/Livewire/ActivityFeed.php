<?php

namespace App\Livewire;

use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Models\Event;
use App\Support\Scope;
use App\Support\Value;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Section 8: every event, newest first, with filters and a search on object labels.
 * Dates in the filter are Central time; storage is UTC.
 */
#[Layout('components.layouts.app')]
#[Title('Activity feed')]
class ActivityFeed extends Component
{
    use ReadsNullTextAsEmpty;
    use WithPagination;

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $person = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $class = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $ipClass = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $event = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $from = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $to = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $search = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['person', 'class', 'ipClass', 'event', 'from', 'to', 'search']);
        $this->resetPage();
    }

    public function render(): View
    {
        $tz = Value::string(config('rollcall.display_timezone'));
        $query = Event::query()->with(['site', 'install', 'account.identity']);
        Scope::current()->applyToEvents($query->getQuery());

        if (trim($this->person) !== '') {
            $term = '%'.$this->escapeLike(trim($this->person)).'%';
            $query->where(function ($q) use ($term): void {
                $q->where('events.user_login', 'ilike', $term)
                    ->orWhereHas('account.identity', fn ($i) => $i->where('display_name', 'ilike', $term));
            });
        }

        if (in_array($this->class, (array) config('rollcall.event_classes'), true)) {
            $query->where('event_class', $this->class);
        }

        if (in_array($this->ipClass, (array) config('rollcall.ip_classes'), true)) {
            $query->where('ip_class', $this->ipClass);
        }

        if (preg_match('/^[a-z0-9_.]{3,64}$/', $this->event) === 1) {
            $query->where('event', $this->event);
        }

        if (($from = $this->parseDate($this->from, $tz)) instanceof Carbon) {
            $query->where('occurred_at', '>=', $from->startOfDay()->utc());
        }

        if (($to = $this->parseDate($this->to, $tz)) instanceof Carbon) {
            $query->where('occurred_at', '<', $to->startOfDay()->addDay()->utc());
        }

        if (trim($this->search) !== '') {
            $query->where('object_label', 'ilike', '%'.$this->escapeLike(trim($this->search)).'%');
        }

        return view('livewire.activity-feed', [
            'events' => $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate(50),
            'eventNames' => Event::query()->select('event')->distinct()->orderBy('event')->pluck('event'),
        ]);
    }

    private function parseDate(string $value, string $tz): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value, $tz) ?: null;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
