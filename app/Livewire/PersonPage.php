<?php

namespace App\Livewire;

use App\Livewire\Concerns\HandlesSignals;
use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Identity;
use App\Models\IdentityNote;
use App\Models\Session;
use App\Services\IdentityMerger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Section 9: one person across every install. Accounts, roles per site, sessions, a unified
 * timeline, notes, and (operators only) merge and split.
 */
#[Layout('components.layouts.app')]
class PersonPage extends Component
{
    use HandlesSignals;
    use ReadsNullTextAsEmpty;
    use WithPagination;

    public Identity $identity;

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    #[Url]
    public string $class = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $note = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $mergeSearch = '';

    public ?string $message = null;

    public function mount(Identity $identity): void
    {
        $this->identity = $identity;
    }

    public function updatedClass(): void
    {
        $this->resetPage();
    }

    public function addNote(): void
    {
        Gate::authorize('add-note');
        $this->validate(['note' => [
            'required',
            // Text is already a string here, and a missing value stops at the required rule.
            // @pest-mutate-ignore: RemoveArrayItem
            'string',
            'max:2000',
        ]]);

        IdentityNote::create([
            'identity_id' => $this->identity->id,
            'user_id' => auth()->id(),
            'body' => trim($this->note),
        ]);

        $this->note = '';
        $this->message = 'Note added.';
    }

    public function toggleWebServices(): void
    {
        Gate::authorize('manage-identities');
        $this->identity->forceFill(['is_web_services' => ! $this->identity->is_web_services])->save();
        DashboardAudit::record('web_services', 'identity:'.$this->identity->id, ['is_web_services' => $this->identity->is_web_services]);
        $this->message = $this->identity->is_web_services ? 'Marked as Web Services.' : 'No longer marked as Web Services.';
    }

    public function merge(int $fromId, IdentityMerger $merger): void
    {
        Gate::authorize('manage-identities');
        $user = auth()->user();
        abort_if($user === null, 403);

        $from = Identity::query()->findOrFail($fromId);
        $label = $from->label();

        $this->identity = $merger->merge($this->identity, $from, $user);
        $this->mergeSearch = '';
        $this->message = "Merged {$label} into this person.";
    }

    public function split(int $accountId, IdentityMerger $merger): void
    {
        Gate::authorize('manage-identities');
        $user = auth()->user();
        abort_if($user === null, 403);

        $account = Account::query()->where('identity_id', $this->identity->id)->findOrFail($accountId);

        try {
            $new = $merger->split($account, $user);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->message = $invalidArgumentException->getMessage();

            return;
        }

        $this->redirectRoute('person', ['identity' => $new->id]);
    }

    public function render(): View
    {
        $accounts = Account::query()
            ->with(['install.sites'])
            ->where('identity_id', $this->identity->id)
            ->orderBy('install_id')
            ->get();
        $accountIds = $accounts->pluck('id');

        $timeline = Event::query()
            ->with(['site', 'install', 'account.identity'])
            ->whereIn('account_id', $accountIds)
            ->when(in_array($this->class, (array) config('rollcall.event_classes'), true), fn ($q) => $q->where('event_class', $this->class))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(50);

        return view('livewire.person', [
            'accounts' => $accounts,
            'openSessions' => Session::query()->with('install')->whereIn('account_id', $accountIds)->whereNull('ended_at')->orderByDesc('last_seen_at')->get(),
            'recentSessions' => Session::query()->with('install')->whereIn('account_id', $accountIds)->whereNotNull('ended_at')->orderByDesc('ended_at')->limit(20)->get(),
            'timeline' => $timeline,
            'notes' => $this->identity->identityNotes()->with('user')->get(),
            'candidates' => $this->candidates(),
            'hashCount' => $this->identity->emailHashes()->count(),
            'signals' => $this->identity->signals()->with(['identity', 'install', 'acknowledger'])
                // Recent ones, and any alert nobody has dealt with, however old.
                ->where(fn (Builder $q): Builder => $q->recent()->orWhere(fn (Builder $q): Builder => $q->open()->alertable()))
                ->orderByDesc('last_seen_at')->get(),
            'score' => $this->identity->score(),
        ])->title($this->identity->label());
    }

    /**
     * @return Collection<int, Identity>
     */
    private function candidates(): Collection
    {
        $term = trim($this->mergeSearch);
        if (mb_strlen($term) < 2 || ! Gate::allows('manage-identities')) {
            return new Collection;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return Identity::query()
            ->whereKeyNot($this->identity->id)
            ->where(fn ($q) => $q->where('display_name', 'ilike', $like)
                ->orWhereHas('accounts', fn ($a) => $a->where('user_login', 'ilike', $like)->orWhere('display_name', 'ilike', $like)))
            ->with('accounts.install')
            ->limit(10)
            ->get();
    }
}
