<?php

namespace App\Livewire;

use App\Models\DashboardAudit;
use App\Models\KnownNetwork;
use App\Services\IpClassifier;
use App\Support\Value;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Known networks: labeled address ranges that decide an IP's class before GeoLite2 is asked.
 * Operators manage the list; everyone can read it.
 */
#[Layout('components.layouts.app')]
#[Title('Known networks')]
class KnownNetworks extends Component
{
    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $cidr = '';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $label = '';

    public string $ipClass = 'uams';

    // A property default has no line a test covers, so a run cannot reach it; LivewirePinsTest asserts it.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public string $notes = '';

    public function add(IpClassifier $classifier): void
    {
        Gate::authorize('manage-networks');
        $this->cidr = trim($this->cidr);
        $this->validate([
            'cidr' => [
                'required',
                // The property type makes the value a string before any rule sees it.
                // @pest-mutate-ignore: RemoveArrayItem
                'string',
                'max:49',
                function (string $attr, mixed $value, Closure $fail): void {
                    if (! self::validCidr(Value::string($value))) {
                        $fail('Enter an address range like 192.0.2.0/24 or 2001:db8::/32.');
                    }
                },
            ],
            'label' => [
                'required',
                // Text is already a string here, and a missing value stops at the required rule.
                // @pest-mutate-ignore: RemoveArrayItem
                'string',
                'max:255',
            ],
            'ipClass' => ['required', 'in:'.implode(',', Value::strings(config('rollcall.ip_classes')))],
            'notes' => [
                // Only a hand-edited null tells this apart, and that is a server error today (#116), not behavior to pin.
                // @pest-mutate-ignore: RemoveArrayItem
                'nullable',
                // Text is already a string here, and anything else is skipped by the rule above.
                // @pest-mutate-ignore: RemoveArrayItem
                'string',
                'max:1000',
            ],
        ]);

        $network = KnownNetwork::create(['cidr' => $this->cidr, 'label' => $this->label, 'ip_class' => $this->ipClass, 'notes' => $this->notes ?: null]);
        $classifier->forget();
        DashboardAudit::record('network_add', 'network:'.$network->id, ['cidr' => $network->cidr, 'class' => $network->ip_class]);
        $this->reset(['cidr', 'label', 'notes']);
    }

    public function remove(int $id, IpClassifier $classifier): void
    {
        Gate::authorize('manage-networks');
        $network = KnownNetwork::query()->findOrFail($id);
        DashboardAudit::record('network_remove', 'network:'.$network->id, ['cidr' => $network->cidr, 'class' => $network->ip_class]);
        $network->delete();
        $classifier->forget();
    }

    public static function validCidr(string $value): bool
    {
        if (preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#', $value, $m) !== 1) {
            return false;
        }

        $ip = filter_var($m[1], FILTER_VALIDATE_IP);
        if ($ip === false) {
            return false;
        }

        $max = str_contains($ip, ':') ? 128 : 32;

        // Digits compare as a number either way.
        // @pest-mutate-ignore: RemoveIntegerCast
        return (int) $m[2] <= $max;
    }

    public function render(): View
    {
        return view('livewire.known-networks', [
            'networks' => KnownNetwork::query()->orderBy('ip_class')->orderBy('cidr')->get(),
        ]);
    }
}
