<?php

use App\Livewire\ActiveNow;
use App\Livewire\ActivityFeed;
use App\Livewire\Alerts;
use App\Livewire\CurrentlyLoggedIn;
use App\Livewire\PersonPage;
use App\Livewire\SitePage;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\Site;
use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/*
| Characterization pins for the code paths a package update reaches (issue #18). Each one records what
| the app does today, so that a change in a locked dependency fails here first.
*/

/**
 * The snapshot a browser would hold for a freshly mounted component.
 */
function freshSnapshot(string $component): string
{
    return (string) json_encode(Livewire::test($component)->snapshot);
}

/**
 * One real round trip through the update route, middleware included.
 */
function postUpdate(TestCase $test, string $snapshot, array $updates = [], array $calls = []): TestResponse
{
    return $test->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls]],
    ]);
}

/**
 * One ingested event, so that a site and an identity exist.
 */
function ingestOnePerson(): void
{
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);
}

it('refuses a Livewire update without a signed-in user', function (): void {
    $this->actingAs(User::factory()->create());
    $snapshot = freshSnapshot(ActivityFeed::class);
    auth()->logout();

    postUpdate($this, $snapshot, ['search' => 'abc'])->assertUnauthorized();

    expect(DashboardAudit::where('action', 'livewire')->count())->toBe(0);
});

it('answers 401 to a Livewire update from a disabled user', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $snapshot = freshSnapshot(ActivityFeed::class);
    $user->forceFill(['disabled_at' => now()])->save();

    postUpdate($this, $snapshot, ['search' => 'abc'])->assertUnauthorized();

    $this->assertGuest();
});

it('audits a real update with its component, calls, and changed properties', function (): void {
    $this->actingAs(User::factory()->create());

    postUpdate(
        $this,
        freshSnapshot(ActivityFeed::class),
        ['search' => 'abc', 'to' => '2026-01-31'],
        [['method' => 'clearFilters', 'params' => [], 'path' => '']],
    )->assertOk();

    $row = DashboardAudit::where('action', 'livewire')->sole();

    expect($row->target)->toBe('activity-feed')
        ->and($row->detail['calls'])->toBe(['clearFilters'])
        ->and($row->detail['updates'])->toEqual(['search' => 'abc', 'to' => '2026-01-31']);
});

it('applies two URL properties set in one request', function (): void {
    $this->actingAs(User::factory()->create());

    $response = postUpdate($this, freshSnapshot(ActivityFeed::class), ['search' => 'abc', 'to' => '2026-01-31'])->assertOk();

    $data = json_decode((string) $response->json('components.0.snapshot'), true)['data'];

    expect($data['search'])->toBe('abc')
        ->and($data['to'])->toBe('2026-01-31');
});

it('reads every ActivityFeed filter from the query string', function (): void {
    $this->actingAs(User::factory()->create());
    $filters = [
        'person' => 'marlowe',
        'class' => 'auth',
        'ipClass' => 'uams',
        'event' => 'login.success',
        'from' => '2026-01-01',
        'to' => '2026-01-31',
        'search' => 'annual report',
    ];

    $page = Livewire::withQueryParams($filters)->test(ActivityFeed::class);

    foreach ($filters as $property => $value) {
        $page->assertSet($property, $value);
    }
});

it('refuses a client change to a locked property, with debug on and off', function (bool $debug): void {
    config(['app.debug' => $debug]);
    $this->actingAs(User::factory()->create());

    $response = postUpdate($this, freshSnapshot(CurrentlyLoggedIn::class), ['sort' => 'user_login']);

    expect($response->isSuccessful())->toBeFalse()
        ->and($response->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and((string) $response->getContent())->not->toContain('"snapshot"');
})->with(['debug on' => true, 'debug off' => false]);

it('moves to the next and previous page from a fresh mount', function (string $component, Closure $parameters): void {
    $this->actingAs(User::factory()->create());

    ingestOnePerson();
    // An empty model would be injected if the parameters were not passed, so prove they are real.
    foreach ($parameters() as $model) {
        expect($model->exists)->toBeTrue();
    }

    Livewire::test($component, $parameters())
        ->call('nextPage')
        ->assertSet('paginators.page', 2)
        ->call('previousPage')
        ->assertSet('paginators.page', 1);

    Livewire::test($component, $parameters())
        ->call('previousPage')
        ->assertSet('paginators.page', 1);
})->with([
    'activity feed' => [ActivityFeed::class, fn (): array => []],
    'currently logged in' => [CurrentlyLoggedIn::class, fn (): array => []],
    'active now' => [ActiveNow::class, fn (): array => []],
    'alerts' => [Alerts::class, fn (): array => []],
    'person' => [PersonPage::class, fn (): array => ['identity' => Identity::query()->sole()]],
    'site' => [SitePage::class, fn (): array => ['site' => Site::query()->sole()]],
]);

it('parses quoted, interpolated, and commented values in an env file', function (): void {
    $parsed = Dotenv::parse(implode("\n", [
        'BASE=example',
        'QUOTED="two words"',
        'NESTED="${BASE}.org"',
        "LITERAL='\${BASE}'",
        'TRAILING=value # a comment',
        'EMPTY=',
    ]));

    expect($parsed)->toBe([
        'BASE' => 'example',
        'QUOTED' => 'two words',
        'NESTED' => 'example.org',
        'LITERAL' => '${BASE}',
        'TRAILING' => 'value',
        'EMPTY' => '',
    ]);
});

it('audits a forged call list before Livewire refuses it', function (): void {
    $this->actingAs(User::factory()->create());

    $response = postUpdate($this, freshSnapshot(ActivityFeed::class), [], [null]);

    expect($response->isSuccessful())->toBeFalse()
        ->and(DashboardAudit::where('action', 'livewire')->sole()->target)->toBe('activity-feed');
});
