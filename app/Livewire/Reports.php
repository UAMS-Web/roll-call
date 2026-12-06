<?php

namespace App\Livewire;

use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Mail\DigestMail;
use App\Models\Identity;
use App\Models\Signal;
use App\Support\Digest;
use App\Support\Scope;
use App\Support\Value;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Section 11: digest previews, the HIPAA Office export, and the off-hours report.
 */
#[Layout('components.layouts.app')]
#[Title('Reports')]
class Reports extends Component
{
    use ReadsNullTextAsEmpty;

    #[Url]
    public string $tab = 'export';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $from = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $to = '';

    public ?int $identityId = null;

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $personSearch = '';

    public function mount(): void
    {
        $tz = Value::string(config('rollcall.display_timezone'));
        $this->from = now()->setTimezone($tz)->subDays(30)->format('Y-m-d');
        $this->to = now()->setTimezone($tz)->format('Y-m-d');
    }

    public function pick(?int $identityId): void
    {
        $this->identityId = $identityId;
        $this->personSearch = '';
    }

    public function render(): View
    {
        // The view reads any other name as a digest, which nothing builds. Anything else is 'export',
        // which therefore needs no place in the list.
        if (! in_array($this->tab, ['offhours', 'daily', 'weekly'], true)) {
            $this->tab = 'export';
        }

        $data = ['identity' => $this->identityId ? Identity::query()->find($this->identityId) : null];

        if ($this->tab === 'export' && mb_strlen(trim($this->personSearch)) >= 2) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($this->personSearch)).'%';
            $data['matches'] = Identity::query()->where('display_name', 'ilike', $like)
                ->orWhereHas('accounts', fn ($a) => $a->where('user_login', 'ilike', $like))->limit(8)->get();
        }

        if ($this->tab === 'offhours') {
            $tz = Value::string(config('rollcall.display_timezone'));
            $from = $this->date($this->from, $tz)?->startOfDay()->utc() ?? now()->subDays(30);
            $end = $this->date($this->to, $tz)?->startOfDay()->addDay()->utc();
            $query = Signal::query()->with('identity')->where('kind', 'off_hours')->where('last_seen_at', '>=', $from)
                // The midnight that ends a range belongs to the next day; with no end date, now is included.
                ->where('last_seen_at', $end === null ? '<=' : '<', $end ?? now());
            Scope::current()->applyToSignals($query->getQuery());
            $data['offHours'] = $query->orderByDesc('last_seen_at')->limit(500)->get();
        }

        if ($this->tab === 'daily' || $this->tab === 'weekly') {
            $data['digestHtml'] = new DigestMail(Digest::build($this->tab))->render();
        }

        return view('livewire.reports', $data);
    }

    private function date(string $value, string $tz): ?Carbon
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? (Carbon::createFromFormat('Y-m-d', $value, $tz) ?: null) : null;
    }
}
