<?php

use App\Models\Account;
use App\Models\Event;
use App\Models\Identity;
use App\Models\KnownNetwork;
use App\Models\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('links accounts on different installs to one identity by email hash', function (): void {
    [$a, $keyA] = makeInstall();
    [$b, $keyB] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);

    signedPost('/api/v1/events', $a, $keyA, envelope(1, ['events' => [sampleEvent(['user_id' => 5])]]))->assertStatus(202);
    signedPost('/api/v1/events', $b, $keyB, envelope(1, ['events' => [sampleEvent(['user_id' => 81])]]))->assertStatus(202);

    expect(Account::count())->toBe(2)
        ->and(Identity::count())->toBe(1)
        ->and(Account::pluck('identity_id')->unique()->count())->toBe(1);
});

it('records last login, roles per blog, super admin, and deletion on the account', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['blog_id' => 3, 'roles' => ['administrator']]),
        sampleEvent(['event' => 'superadmin.granted', 'roles' => []]),
    ]]))->assertStatus(202);

    $account = Account::firstOrFail();
    expect($account->last_login_at)->not->toBeNull()
        ->and($account->rolesFor(3))->toBe(['administrator'])
        ->and($account->is_super_admin)->toBeTrue();

    signedPost('/api/v1/events', $install, $key, envelope(2, ['events' => [sampleEvent(['event' => 'user.deleted', 'roles' => []])]]))->assertStatus(202);
    expect($account->fresh()->deleted_in_wp_at)->not->toBeNull();
});

it('creates a site row for each blog ID it sees', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['blog_id' => 1]), sampleEvent(['blog_id' => 4])]]))->assertStatus(202);

    expect(Site::where('install_id', $install->id)->pluck('blog_id')->sort()->values()->all())->toBe([1, 4]);
});

it('classifies IPs against known networks', function (): void {
    KnownNetwork::create(['cidr' => '192.0.2.0/24', 'label' => 'Example office', 'ip_class' => 'uams']);
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['ip' => '192.0.2.44']),
        sampleEvent(['ip' => '203.0.113.9']),
    ]]))->assertStatus(202);

    expect(Event::orderBy('ip')->pluck('ip_class', 'ip')->all())->toBe(['192.0.2.44' => 'uams', '203.0.113.9' => 'unknown']);
});

it('refuses to update or delete an event through the model', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);
    $event = Event::firstOrFail();

    expect(fn () => $event->forceFill(['object_label' => 'edited'])->save())->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);
});

it('refuses to update or delete an event in the database itself', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);

    expect(fn () => DB::table('events')->update(['object_label' => 'edited']))->toThrow(QueryException::class);
});

it('refuses to delete an event in the database itself', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);

    expect(fn () => DB::table('events')->delete())->toThrow(QueryException::class);
});

it('lets a retention transaction remove rows when it opts in', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);

    DB::transaction(function (): void {
        DB::statement("select set_config('rollcall.retention', 'on', true)");
        DB::table('events')->update(['ip' => null]);
    });

    expect(Event::first()->ip)->toBeNull();
});
