<?php

namespace App\Livewire;

use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Models\BlockedAddress;
use App\Models\Install;
use App\Services\Blocklist;
use App\Support\Value;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The failed-login block list. Operators add and remove entries; everyone can read the list.
 */
#[Layout('components.layouts.app')]
#[Title('Block list')]
class BlocklistPage extends Component
{
    use ReadsNullTextAsEmpty;

    #[Url]
    public string $show = 'active';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $cidr = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $days = 7;

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $installId = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $reason = '';

    public function add(Blocklist $blocklist): void
    {
        Gate::authorize('manage-blocklist');
        $this->cidr = trim($this->cidr);
        $this->validate([
            'cidr' => [
                'required',
                // The property type makes the value a string before any rule sees it.
                // @pest-mutate-ignore: RemoveArrayItem
                'string',
                'max:49',
                function (string $attr, mixed $value, Closure $fail) use ($blocklist): void {
                    if ($refusal = $blocklist->refusal(Value::string($value))) {
                        $fail($refusal);
                    }
                },
            ],
            'days' => ['required', 'in:'.implode(',', Blocklist::DURATIONS)],
            'installId' => [
                // Skipped for an empty ID, which means every install; spaces alone are not empty.
                Rule::requiredIf($this->installId !== ''),
                // Bail, so the database never reads text that is not a whole number it can hold.
                // The framework already skips exists once a rule has failed, so removing it changes nothing.
                // @pest-mutate-ignore: RemoveArrayItem
                'bail',
                'regex:/^[0-9]{1,18}$/D',
                'exists:installs,id',
            ],
            'reason' => [
                'required',
                // Text is already a string here, and a missing value stops at the required rule.
                // @pest-mutate-ignore: RemoveArrayItem
                'string',
                'max:1000',
            ],
        ]);

        $user = auth()->user();
        abort_if($user === null, 403);

        $blocklist->add(
            $this->cidr,
            $this->days,
            $this->reason,
            $user,
            // Only digits pass the rule above, and they convert the same without the cast.
            // @pest-mutate-ignore: RemoveIntegerCast
            $this->installId === '' ? null : (int) $this->installId,
        );
        $this->reset(['cidr', 'reason', 'installId']);
        $this->days = 7;
    }

    public function remove(int $id, Blocklist $blocklist): void
    {
        Gate::authorize('manage-blocklist');
        $user = auth()->user();
        abort_if($user === null, 403);

        $entry = BlockedAddress::query()->findOrFail($id);
        if ($entry->removed_at === null) {
            $blocklist->remove($entry, $user);
        }
    }

    public function render(): View
    {
        $query = BlockedAddress::query()->with(['install', 'creator', 'remover']);
        match ($this->show) {
            'expired' => $query->whereNull('removed_at')->where('expires_at', '<=', now()),
            'removed' => $query->whereNotNull('removed_at'),
            default => $query->active(),
        };

        $installs = Install::query()->active()->orderBy('name')->get();
        $blocklist = app(Blocklist::class);

        return view('livewire.blocklist', [
            'entries' => $query->orderByDesc('created_at')->limit(500)->get(),
            'installs' => $installs,
            'sync' => $installs->mapWithKeys(fn (Install $i): array => [$i->id => $i->blocklist_version !== null && $i->blocklist_version === $blocklist->forInstall($i)['version']]),
        ]);
    }
}
