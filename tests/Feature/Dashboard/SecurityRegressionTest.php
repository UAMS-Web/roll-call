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
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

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
    expect(DashboardAudit::where('action', 'livewire')->count())->toBe(0);

    $run(['snapshot' => $snapshot, 'calls' => [['method' => '$refresh', 'params' => []]], 'updates' => ['sort' => 'login_at']]);
    $run(['snapshot' => $snapshot, 'calls' => [['method' => 'merge', 'params' => [42]]], 'updates' => []]);

    $rows = DashboardAudit::where('action', 'livewire')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->detail['updates'])->toBe(['sort' => 'login_at'])
        ->and($rows[1]->detail['params'])->toBe(['42']);
});
