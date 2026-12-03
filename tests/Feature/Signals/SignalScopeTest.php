<?php

use App\Livewire\Alerts;
use App\Models\Account;
use App\Models\Identity;
use App\Models\Signal;
use App\Models\User;
use App\Support\Scope;
use Livewire\Livewire;

it('limits alerts to the selected install and to people with an account on it', function (): void {
    [$clinic] = makeInstall(['name' => 'Example Clinic Network']);
    [$library] = makeInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);

    $signal = fn (string $evidence, array $about): Signal => Signal::create($about + [
        'kind' => 'privilege_escalation', 'weight' => 6, 'fingerprint' => 'scope:'.$evidence, 'evidence' => $evidence,
        'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subMinutes(10),
    ]);
    $person = function (string $name, int $installId): int {
        $identity = Identity::create(['display_name' => $name]);
        Account::forceCreate(['install_id' => $installId, 'wp_user_id' => 7, 'identity_id' => $identity->id, 'first_seen_at' => now()]);

        return $identity->id;
    };

    $signal('About the clinic install itself.', ['install_id' => $clinic->id]);
    $signal('About a person with a clinic account.', ['identity_id' => $person('Rae Marlowe', $clinic->id)]);
    $signal('About the library install itself.', ['install_id' => $library->id]);
    $signal('About a person with only a library account.', ['identity_id' => $person('Tunde Okafor', $library->id)]);

    $this->actingAs(User::factory()->create());
    session()->put(Scope::SESSION_KEY, 'install:'.$clinic->id);

    Livewire::test(Alerts::class)
        ->assertSee('About the clinic install itself.')
        ->assertSee('About a person with a clinic account.')
        ->assertDontSee('About the library install itself.')
        ->assertDontSee('About a person with only a library account.');
});
