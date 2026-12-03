<?php

use App\Livewire\ActiveNow;
use App\Livewire\ActivityFeed;
use App\Livewire\Alerts;
use App\Livewire\BlocklistPage;
use App\Livewire\CurrentlyLoggedIn;
use App\Livewire\PersonPage;
use App\Livewire\SitePage;
use App\Mail\AlertMail;
use App\Mail\DigestMail;
use App\Models\Batch;
use App\Models\BlockedAddress;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\Site;
use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/*
| Characterization pins for the code paths a package update reaches (issues #18 and #64). Each one records what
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

// Text a person controls, and how the HTML part of a mail shows it. A single backslash in front of a
// bracket is consumed by Markdown; nothing else changes, and none of it becomes a link or an image.
dataset('mail text', [
    'link syntax' => ['[Verify](https://evil.example)', '[Verify](https://evil.example)'],
    'backslash before the opening bracket' => ['\\[Verify](https://evil.example)', '[Verify](https://evil.example)'],
    'two backslashes' => ['\\\\[Verify](https://evil.example)', '\\[Verify](https://evil.example)'],
    'backslash before the closing bracket' => ['[Verify\\](https://evil.example)', '[Verify](https://evil.example)'],
    'image syntax' => ['![Verify](https://evil.example)', '![Verify](https://evil.example)'],
    'domain login' => ['CLINIC\\rmarlowe', 'CLINIC\\rmarlowe'],
    'trailing backslash' => ['rmarlowe\\', 'rmarlowe\\'],
]);

it('keeps person-supplied text in an alert mail from becoming markup', function (string $typed, string $shown): void {
    $html = new AlertMail('[Roll Call] test', "Login by {$typed} today", 'https://roll-call.test/alerts')->render();

    expect($html)->toContain("Login by {$shown} today")
        ->not->toContain('href="https://evil.example"')
        ->not->toContain('src="https://evil.example"');
})->with('mail text');

it('keeps person-supplied text in a digest mail from becoming markup', function (string $typed, string $shown): void {
    $html = new DigestMail([
        'type' => 'weekly', 'title' => 'Roll Call weekly digest', 'period' => 'the last 7 days',
        'mostLogins' => collect([(object) ['person' => "Person {$typed} end", 'logins' => 3, 'ips' => 1, 'browsers' => 1]]),
        'sharing' => collect(), 'roleChanges' => collect(), 'exports' => 0,
    ])->render();

    expect($html)->toContain("Person {$shown} end: 3 logins")
        ->not->toContain('href="https://evil.example"')
        ->not->toContain('src="https://evil.example"');
})->with('mail text');

it('refuses an object with an empty key where ingest expects a list', function (string $uri, Closure $body, string $field): void {
    [$install, $key] = makeInstall();

    $response = signedPost($uri, $install, $key, envelope(1, $body()))->assertStatus(422);

    expect($response->json('fields'))->toContain($field)
        ->and(Batch::count())->toBe(0);
})->with(function (): array {
    $now = fn (): string => now()->utc()->format('Y-m-d\TH:i:s.u\Z');
    $roster = fn (): array => ['id' => (string) Str::uuid(), 'taken_at' => $now(), 'page' => 1, 'pages' => 1];
    $health = fn (array $extra): array => $extra + ['multisite' => false, 'queue_depth' => 0, 'sites' => []];
    $account = fn (array $extra): array => $extra + ['user_id' => 12, 'user_login' => 'rmarlowe'];

    return [
        'events' => ['/api/v1/events', fn (): array => ['events' => ['' => sampleEvent()]], 'events'],
        'event roles' => ['/api/v1/events', fn (): array => ['events' => [sampleEvent(['roles' => ['' => 'editor']])]], 'events.0.roles'],
        'sessions' => ['/api/v1/sessions', fn (): array => ['census' => ['taken_at' => $now(), 'complete' => true], 'sessions' => ['' => sampleSession()]], 'sessions'],
        'accounts' => ['/api/v1/accounts', fn (): array => ['roster' => $roster(), 'accounts' => ['' => $account([])]], 'accounts'],
        'unfiltered_html_blogs' => ['/api/v1/accounts', fn (): array => ['roster' => $roster(), 'accounts' => [$account(['unfiltered_html_blogs' => ['' => 1]])]], 'accounts.0.unfiltered_html_blogs'],
        'sites' => ['/api/v1/health', fn (): array => $health(['sites' => ['' => ['blog_id' => 1]]]), 'sites'],
        'disabled_classes' => ['/api/v1/health', fn (): array => $health(['disabled_classes' => ['' => 'content']]), 'disabled_classes'],
    ];
});

it('limits a block entry to an install that exists', function (): void {
    [$install] = makeInstall();
    $this->actingAs(User::factory()->create());
    $form = fn (int $installId) => Livewire::test(BlocklistPage::class)
        ->set('cidr', '203.0.113.7')->set('days', 30)->set('reason', 'Password guessing')
        ->set('installId', (string) $installId)->call('add');

    $form($install->id + 999)->assertHasErrors('installId');
    expect(BlockedAddress::count())->toBe(0);

    $form($install->id)->assertHasNoErrors();
    expect(BlockedAddress::firstOrFail()->install_id)->toBe($install->id);
});

/**
 * A well-formed address of exactly this many characters (251 or more).
 */
function addressOfLength(int $length): string
{
    $head = str_repeat('a', 64).'@'.str_repeat(str_repeat('b', 62).'.', 2);

    return $head.str_repeat('c', $length - strlen($head) - 4).'.org';
}

// The form's own rule is max:255, so 255 characters is refused by the email rule alone.
it('answers a sign-in address that is too long or not UTF-8 with a form error', function (string $email): void {
    $this->from('/login')->post('/login', ['email' => $email, 'password' => 'correct horse'])->assertRedirect('/login');

    // What the session handler was given. The test's store also keeps the values in memory, which would
    // hide a payload that could not be encoded.
    $session = app('session.store');
    $stored = json_decode(decrypt($session->getHandler()->read($session->getId())), true);
    expect($stored)->toBeArray()->toHaveKey('_old_input.email');

    // Read from the next page, as a browser would. A session assertion here would age the flashed error away.
    $this->get('/login')->assertOk()->assertSee('The email field must be a valid email address.');
    $this->assertGuest();
    // Refused by validation: the address never reached the credential check.
    expect(DashboardAudit::where('action', 'login_failed')->count())->toBe(0);
})->with([
    '255 characters' => [fn (): string => addressOfLength(255)],
    'invalid UTF-8' => ["nh\xB1ale@example.org"],
]);

it('lets a 254 character address through to the credential check', function (): void {
    $this->post('/login', ['email' => addressOfLength(254), 'password' => 'correct horse'])->assertSessionHasErrors('email');

    expect(strlen(addressOfLength(254)))->toBe(254)
        ->and(DashboardAudit::where('action', 'login_failed')->count())->toBe(1);
});
