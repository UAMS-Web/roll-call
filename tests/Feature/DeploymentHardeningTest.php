<?php

use App\Models\DashboardAudit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('gives a separate app login read and add only on events and the audit log', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);

    // Roles are cluster-wide, but this runs inside the test transaction and is rolled back with it.
    DB::statement('create role rollcall_test_app nologin');
    $this->artisan('rollcall:db-grant', ['--app-role' => 'rollcall_test_app'])->assertSuccessful();

    DB::statement('set local role rollcall_test_app');
    try {
        expect(DB::table('events')->count())->toBe(1);
        DB::table('dashboard_audit')->insert(['action' => 'view', 'occurred_at' => now()]);
        DB::table('accounts')->update(['display_name' => 'ok to change']);

        foreach ([
            fn (): bool => DB::statement('savepoint s1') && DB::table('events')->update(['object_label' => 'rewritten']),
            fn (): bool => DB::statement('savepoint s1') && DB::table('events')->delete(),
            fn (): bool => DB::statement('savepoint s1') && DB::table('dashboard_audit')->delete(),
            fn (): bool => DB::statement('savepoint s1') && DB::statement("select set_config('rollcall.retention', 'on', true)") && DB::table('events')->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The app login changed an append-only table.');
            } catch (QueryException $e) {
                expect($e->getMessage())->toContain('permission denied');
                DB::statement('rollback to savepoint s1');
            }
        }
    } finally {
        DB::statement('reset role');
    }
});

it("keeps a deleted hub user's name on the audit log, even with retention switched on", function (): void {
    [$rae, $lee] = User::factory()->count(2)->create()->all();
    $row = DashboardAudit::record('view', '/people/1', [], $rae->id);
    DB::statement('create role rollcall_test_app nologin');
    $this->artisan('rollcall:db-grant', ['--app-role' => 'rollcall_test_app'])->assertSuccessful();

    DB::statement('set local role rollcall_test_app');
    try {
        DB::statement("select set_config('rollcall.retention', 'on', true)");
        DB::statement('savepoint s1');
        try {
            DB::table('users')->where('id', $rae->id)->delete();
            $deleted = true;
        } catch (QueryException $e) {
            $deleted = false;
            expect($e->getCode())->toBe('23503');
            DB::statement('rollback to savepoint s1');
        }

        $other = DB::table('users')->where('id', $lee->id)->delete();
    } finally {
        DB::statement('reset role');
    }

    expect([$deleted, $other, $row->fresh()?->user_id])->toBe([false, 1, $rae->id]);
});

it('skips granting when the app and owner logins are the same', function (): void {
    $this->artisan('rollcall:db-grant')->expectsOutputToContain('Nothing to grant')->assertSuccessful();
});

it('refuses odd login names', function (): void {
    $this->artisan('rollcall:db-grant', ['--app-role' => 'x"; drop table events; --'])->assertFailed();
});

it('keeps the dashboard to allowed networks but never the agent API', function (): void {
    config(['rollcall.dashboard_allowed_cidrs' => ['192.0.2.0/24']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->get('/login')->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.8'])->get('/login')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->actingAs(User::factory()->create())->get('/')->assertForbidden();

    [$install, $key] = makeInstall();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]))->assertStatus(202);
});
