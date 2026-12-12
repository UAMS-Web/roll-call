<?php

use App\Http\Middleware\AuditLivewireUpdate;
use App\Livewire\ActiveNow;
use App\Livewire\CurrentlyLoggedIn;
use App\Models\DashboardAudit;
use App\Models\Session;
use App\Models\User;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('does not let a client set the sessions sort to raw SQL', function (string $component): void {
    [$install] = makeInstall();
    Session::create(['install_id' => $install->id, 'token_hash' => str_repeat('c', 64), 'first_seen_at' => now(), 'last_census_at' => now(), 'last_seen_at' => now()]);
    $this->actingAs(User::factory()->role(User::AUDITOR)->create());

    // A table that does not exist fails at planning time, so reaching the query would raise a database error.
    Livewire::test($component)->set('sort', '(select 1 from rollcall_no_such_table)');
})->with([CurrentlyLoggedIn::class, ActiveNow::class])->throws(CannotUpdateLockedPropertyException::class);

it('still sorts by the allowed columns', function (): void {
    $this->actingAs(User::factory()->role(User::AUDITOR)->create());

    Livewire::test(CurrentlyLoggedIn::class)->call('sortBy', 'login_at')->assertSet('sort', 'login_at')
        ->call('sortBy', 'password')->assertSet('sort', 'login_at');
});

it('audits a refresh that also changes a property, and records call arguments', function (): void {
    $user = User::factory()->create();
    $middleware = new AuditLivewireUpdate;
    $snapshot = json_encode(['memo' => ['name' => 'currently-logged-in']]);
    $run = function (array $component) use ($middleware, $user): void {
        $request = Request::create('/livewire/update', 'POST', ['components' => [$component]]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        $middleware->handle($request, fn (): ResponseFactory|Response => response('ok'));
    };

    $run(['snapshot' => $snapshot, 'calls' => [['method' => '$refresh', 'params' => []]], 'updates' => []]);

    $run(['snapshot' => $snapshot, 'calls' => [['method' => '$refresh', 'params' => []]], 'updates' => ['sort' => 'login_at']]);
    $run(['snapshot' => $snapshot, 'calls' => [['method' => 'merge', 'params' => [42]]], 'updates' => []]);

    $rows = DashboardAudit::where('action', 'livewire')->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows[0]->detail)->toBe(['calls' => ['$refresh']])
        ->and($rows[1]->detail['updates'])->toBe(['sort' => 'login_at'])
        ->and($rows[2]->detail['params'])->toBe(['42']);
});

it('audits a refresh of a component that does not poll, every time', function (): void {
    $user = User::factory()->create();
    $person = fn (int $id): array => ['snapshot' => json_encode(['memo' => ['name' => 'person-page', 'path' => 'people/'.$id]]), 'calls' => [], 'updates' => []];

    foreach ([$person(1), $person(1), $person(2)] as $component) {
        $request = Request::create('/livewire/update', 'POST', ['components' => [$component]]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
    }

    expect(DashboardAudit::where('action', 'livewire')->orderBy('id')->get()->map->only(['target', 'detail'])->all())->toBe([
        ['target' => 'person-page', 'detail' => ['path' => 'people/1']],
        ['target' => 'person-page', 'detail' => ['path' => 'people/1']],
        ['target' => 'person-page', 'detail' => ['path' => 'people/2']],
    ]);
});

it("audits a polling page's polls once every ten minutes for each user and page", function (): void {
    $this->freezeTime();
    [$rae, $lee] = User::factory()->count(2)->create()->all();
    $poll = function (?User $user, string $path, string $name = 'site-page', array $calls = [['method' => '$refresh']]): void {
        $request = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => json_encode(['memo' => ['name' => $name, 'path' => $path]]), 'calls' => $calls, 'updates' => []]]]);
        $request->setUserResolver(fn (): ?User => $user);
        $request->setLaravelSession(app('session.store'));
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
    };
    $count = fn (): int => DashboardAudit::where('action', 'livewire')->count();

    $poll($rae, 'sites/1');
    $poll($rae, 'sites/1', calls: []);
    $first = $count();
    $poll($rae, 'sites/2');
    $poll($lee, 'sites/1');
    $poll($rae, 'sites/1', 'alerts');
    $others = $count();
    $this->travel(AuditLivewireUpdate::POLL_SECONDS - 1)->seconds();
    $poll($rae, 'sites/1');
    $before = $count();
    $this->travel(1)->seconds();
    $poll($rae, 'sites/1');

    $poll(null, 'sites/1');

    expect([$first, $others, $before, $count()])->toBe([1, 4, 4, 6])
        ->and(Cache::get('rollcall:poll-audit:'.$rae->id.':site-page:'.sha1('sites/1')))->toBeTrue()
        ->and(Cache::has('rollcall:poll-audit::site-page:'.sha1('sites/1')))->toBeTrue()
        ->and(AuditLivewireUpdate::POLL_SECONDS)->toBe(600);
});

it('names in its poll list every component whose view polls', function (): void {
    $polling = collect(glob(resource_path('views/livewire/*.blade.php')) ?: [])
        ->filter(fn (string $file): bool => str_contains((string) file_get_contents($file), 'wire:poll'))
        ->map(fn (string $file): string => basename($file, '.blade.php'))->values()->all();
    $views = collect(glob(app_path('Livewire/*.php')) ?: [])
        ->mapWithKeys(function (string $file): array {
            preg_match("/view\\('livewire\\.([a-z-]+)'/", (string) file_get_contents($file), $m);

            return [Str::kebab(basename($file, '.php')) => $m[1] ?? null];
        });

    expect($polling)->not->toBeEmpty()
        ->and($views->filter(fn (?string $view): bool => in_array($view, $polling, true))->keys()->sort()->values()->all())->toBe(AuditLivewireUpdate::polling());
});

it('audits the other components of a request after skipping a poll', function (): void {
    $user = User::factory()->create();
    $components = [
        ['snapshot' => json_encode(['memo' => ['name' => 'alerts', 'path' => 'alerts']]), 'calls' => [], 'updates' => []],
        ['snapshot' => json_encode(['memo' => ['name' => 'person-page', 'path' => 'people/1']]), 'calls' => [], 'updates' => []],
    ];

    foreach ([1, 2] as $n) {
        $request = Request::create('/livewire/update', 'POST', ['components' => $components]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
    }

    expect(DashboardAudit::where('action', 'livewire')->orderBy('id')->pluck('target')->all())->toBe(['alerts', 'person-page', 'person-page']);
});

it('signs out a disabled user or a sign-in past its limit before a Livewire update', function (bool $disabled, int $age): void {
    config(['rollcall.absolute_session_hours' => 2]);
    $user = User::factory()->create(['disabled_at' => $disabled ? now() : null]);
    $this->actingAs($user);
    $request = Request::create('/livewire/update', 'POST', ['components' => [['calls' => [['method' => 'save']]]]]);
    $request->setUserResolver(fn () => $user);
    $request->setLaravelSession(app('session.store'));
    $request->session()->put('rollcall.authenticated_at', now()->getTimestamp() - $age);

    try {
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
        $status = 200;
    } catch (HttpException $httpException) {
        $status = $httpException->getStatusCode();
    }

    expect([$status, auth()->check(), DashboardAudit::where('action', 'livewire')->count()])->toBe([401, false, 0]);
})->with(['disabled' => [true, 0], 'too old' => [false, 7201]]);

it('signs out a sign-in idle past the session lifetime, whatever its pages poll', function (): void {
    config(['session.lifetime' => 120]);
    $this->freezeTime();
    $user = User::factory()->create();
    $this->actingAs($user);
    $session = app('session.store');
    $send = function (array $component) use ($user, $session): int {
        $request = Request::create('/livewire/update', 'POST', ['components' => [$component]]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession($session);
        try {
            (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));

            return 200;
        } catch (HttpException $httpException) {
            return $httpException->getStatusCode();
        }
    };
    $poll = ['snapshot' => json_encode(['memo' => ['name' => 'alerts', 'path' => 'alerts']]), 'calls' => [], 'updates' => []];
    $action = ['snapshot' => json_encode(['memo' => ['name' => 'alerts', 'path' => 'alerts']]), 'calls' => [['method' => 'acknowledge', 'params' => [1]]], 'updates' => []];

    $statuses = [$send($action)];
    $this->travel(100)->minutes();
    $statuses[] = $send($poll);
    $this->travel(20)->minutes();
    // Exactly the lifetime since the last action: still signed in, and a real action resets the clock.
    $statuses[] = $send($action);
    $this->travel(120)->minutes();
    $statuses[] = $send($poll);
    $this->travel(1)->seconds();
    $statuses[] = $send($poll);

    expect($statuses)->toBe([200, 200, 200, 200, 401])
        ->and(auth()->check())->toBeFalse();
});

it('starts a fresh idle clock when someone signs in again after a poll signed them out', function (): void {
    config(['session.lifetime' => 120]);
    $this->freezeTime();
    $user = User::factory()->create(['email' => 'rdavis@example.org', 'password' => 'correct horse']);
    $this->actingAs($user);
    $session = app('session.store');
    $session->put('rollcall.active_at', now()->getTimestamp());
    $this->travel(121)->minutes();
    $request = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => json_encode(['memo' => ['name' => 'alerts', 'path' => 'alerts']]), 'calls' => [], 'updates' => []]]]);
    $request->setUserResolver(fn () => $user);
    $request->setLaravelSession($session);
    try {
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
        $status = 200;
    } catch (HttpException $httpException) {
        $status = $httpException->getStatusCode();
    }

    expect([$status, $session->has('rollcall.active_at')])->toBe([401, false]);

    // Even a stamp left behind some other way must not end the new sign-in.
    $session->put('rollcall.active_at', now()->subDay()->getTimestamp());
    $this->post('/login', ['email' => 'rdavis@example.org', 'password' => 'correct horse'])->assertRedirect('/login/totp');
    $this->post('/login/totp', ['code' => (new Google2FA)->getCurrentOtp($user->totp_secret)])->assertRedirect('/');
    $this->get('/')->assertSuccessful();
    $this->assertAuthenticatedAs($user);
});

it('signs out an idle sign-in on its next page view, and counts a page view as activity', function (): void {
    config(['session.lifetime' => 120]);
    $this->freezeTime();
    $this->actingAs(User::factory()->create());

    $this->get('/alerts')->assertSuccessful();
    $this->travel(120)->minutes();
    $this->get('/alerts')->assertSuccessful();
    $this->travel(120)->minutes();
    $this->get('/alerts')->assertSuccessful();
    $this->travel(121)->minutes();
    $this->get('/alerts')->assertRedirect(route('login'));

    expect(auth()->check())->toBeFalse();
});

it("ends a sign-in made before the user's authenticator was replaced, and keeps one made after", function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['totp_confirmed_at' => now()->subDay()]);
    $this->actingAs($user)->withSession(['rollcall.authenticated_at' => now()->subHour()->getTimestamp()]);
    $this->get('/alerts')->assertSuccessful();

    $this->travel(1)->seconds();
    $this->artisan('rollcall:user-totp', ['email' => $user->email])->assertSuccessful();
    // A real request loads the user from the database; the test's signed-in copy has to be reloaded.
    $this->actingAs($user->refresh())->get('/alerts')->assertRedirect(route('login'));
    expect(auth()->check())->toBeFalse();

    // Signed in again in the same second the new secret was set.
    $this->actingAs($user->refresh())->withSession(['rollcall.authenticated_at' => now()->getTimestamp()]);
    $this->get('/alerts')->assertSuccessful();
});

it('ends a Livewire request from a sign-in made before the authenticator was replaced', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['totp_confirmed_at' => now()]);
    $this->actingAs($user);
    $request = Request::create('/livewire/update', 'POST', ['components' => [['calls' => [['method' => 'save']]]]]);
    $request->setUserResolver(fn () => $user);
    $request->setLaravelSession(app('session.store'));
    $request->session()->put('rollcall.authenticated_at', now()->getTimestamp() - 1);

    try {
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
        $status = 200;
    } catch (HttpException $httpException) {
        $status = $httpException->getStatusCode();
    }

    expect([$status, auth()->check()])->toBe([401, false]);
});

it('records at most 255 characters of the page path, and keys its polls by those characters', function (): void {
    $user = User::factory()->create();
    $long = 'sites/'.str_repeat('9', 400);
    foreach ([$long, $long.'0'] as $path) {
        $request = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => json_encode(['memo' => ['name' => 'site-page', 'path' => $path]]), 'calls' => [], 'updates' => []]]]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));
        (new AuditLivewireUpdate)->handle($request, fn (): ResponseFactory|Response => response('ok'));
    }

    expect(DashboardAudit::where('action', 'livewire')->pluck('detail')->all())->toBe([['path' => mb_substr($long, 0, 255)]]);
});
