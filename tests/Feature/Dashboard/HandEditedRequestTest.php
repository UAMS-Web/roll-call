<?php

use App\Livewire\Alerts;
use App\Livewire\BlocklistPage;
use App\Livewire\KnownNetworks;
use App\Livewire\PersonPage;
use App\Livewire\Reports;
use App\Livewire\SitePage;
use App\Models\BlockedAddress;
use App\Models\Identity;
use App\Models\KnownNetwork;
use App\Models\Signal;
use App\Models\User;
use Livewire\Attributes\Locked;
use Livewire\Livewire;

/** @return array<string, mixed> The mount parameters of a component that needs them. */
function handEditedParameters(string $component): array
{
    return match ($component) {
        PersonPage::class => ['identity' => Identity::create(['display_name' => 'Noor Hale'])],
        SitePage::class => ['site' => makeInstall()[0]->site(1)],
        default => [],
    };
}

it('reads a null for any text property as empty', function (): void {
    $this->actingAs(User::factory()->create());
    $set = [];

    foreach (glob(app_path('Livewire/*.php')) as $file) {
        $component = 'App\\Livewire\\'.basename($file, '.php');
        foreach (new ReflectionClass($component)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            // A locked property refuses every update.
            if ((string) $property->getType() === 'string' && $property->getAttributes(Locked::class) === []) {
                // Empty, or the default where the page replaces a value it does not know.
                Livewire::test($component, handEditedParameters($component))->set($property->name)
                    ->assertSet($property->name, fn (mixed $value): bool => in_array($value, ['', $property->getDefaultValue()], true));
                $set[] = class_basename($component).'.'.$property->name;
            }
        }
    }

    expect($set)->toContain('BlocklistPage.installId', 'Alerts.ackNote', 'KnownNetworks.notes', 'PersonPage.note');
});

/** One request that sets a property and calls an action, as a hand-edited one can. */
function handEdited(string $component, array $updates, string $method, array $parameters = []): mixed
{
    return Livewire::test($component)->update([['method' => $method, 'params' => $parameters, 'path' => '']], $updates);
}

it('shows the export tab for a reports tab it does not have', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get('/reports?tab=nope')->assertOk();
    Livewire::test(Reports::class)->set('tab', 'nope')->assertSet('tab', 'export');
});

it('takes a null install ID as every install', function (): void {
    $this->actingAs(User::factory()->create());
    makeInstall();

    Livewire::test(BlocklistPage::class)->set('cidr', '203.0.113.9')->set('reason', 'Guessing')
        ->update([['method' => 'add', 'params' => [], 'path' => '']], ['installId' => null])
        ->assertHasNoErrors();

    expect(BlockedAddress::query()->sole()->install_id)->toBeNull();
});

it('refuses a null address on the block list', function (): void {
    $this->actingAs(User::factory()->create());

    handEdited(BlocklistPage::class, ['cidr' => null], 'add')->assertHasErrors(['cidr' => 'required']);
});

it('acknowledges with a null note as with none', function (): void {
    $this->actingAs(User::factory()->create());
    $signal = Signal::create([
        'kind' => 'concurrent_ips', 'weight' => 5, 'fingerprint' => 'hand-edited', 'evidence' => 'Two addresses at once',
        'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subHour(),
    ]);

    handEdited(Alerts::class, ['ackNote' => null], 'acknowledge', [$signal->id])->assertHasNoErrors();

    expect($signal->refresh()->acknowledged_at)->not->toBeNull()
        ->and($signal->acknowledged_note)->toBeNull();
});

it('adds a network with null notes as with none', function (): void {
    $this->actingAs(User::factory()->create());

    Livewire::test(KnownNetworks::class)->set('cidr', '192.0.2.0/24')->set('label', 'Example campus')
        ->update([['method' => 'add', 'params' => [], 'path' => '']], ['notes' => null])
        ->assertHasNoErrors();

    expect(KnownNetwork::query()->sole()->notes)->toBeNull();
});

it('leaves a number that is sent as null alone', function (): void {
    $this->actingAs(User::factory()->create());

    handEdited(BlocklistPage::class, ['days' => null], 'add')->assertHasErrors(['days' => 'required']);
});
