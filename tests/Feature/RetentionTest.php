<?php

use App\Jobs\ApplyRetention;
use App\Models\ActivitySample;
use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Session;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function iso(CarbonInterface $at): string
{
    return $at->utc()->format('Y-m-d\TH:i:s.u\Z');
}

function retentionEstate(): void
{
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['occurred_at' => iso(now()->subDays(800)), 'object_label' => 'old login']),
        sampleEvent(['occurred_at' => iso(now()->subDays(400)), 'object_label' => 'year old login']),
        sampleEvent(['event' => 'post.updated', 'occurred_at' => iso(now()->subDays(200)), 'object_type' => 'post', 'object_label' => 'old edit']),
        sampleEvent(['event' => 'post.updated', 'occurred_at' => iso(now()->subDays(10)), 'object_type' => 'post', 'object_label' => 'new edit']),
        sampleEvent(['occurred_at' => iso(now()->subDays(45)), 'ip' => '198.51.100.45', 'object_label' => 'ip to hash']),
    ]]))->assertStatus(202);

    Session::create(['install_id' => $install->id, 'token_hash' => str_repeat('a', 64), 'ip' => '198.51.100.9', 'first_seen_at' => now()->subDays(400), 'last_census_at' => now()->subDays(390), 'ended_at' => now()->subDays(390)]);
    Session::create(['install_id' => $install->id, 'token_hash' => str_repeat('b', 64), 'ip' => '198.51.100.10', 'first_seen_at' => now()->subDays(40), 'last_census_at' => now()->subDays(1)]);
    HealthPing::create(['install_id' => $install->id, 'received_at' => now()->subDays(31)]);
    HealthPing::create(['install_id' => $install->id, 'received_at' => now()]);
    ActivitySample::create(['install_id' => $install->id, 'sampled_at' => now()->subDays(31), 'open_sessions' => 1, 'active_5m' => 0]);
}

it('applies every retention rule and records what it did', function (): void {
    retentionEstate();

    $counts = (new ApplyRetention)->handle();

    expect(Event::pluck('object_label')->sort()->values()->all())->toBe(['ip to hash', 'new edit', 'year old login'])
        ->and(Event::where('object_label', 'ip to hash')->first()->ip)->toBeNull()
        ->and(Event::where('object_label', 'ip to hash')->first()->ip_hash)->toHaveLength(64)
        ->and(Event::where('object_label', 'new edit')->first()->ip)->toBe('198.51.100.7')
        ->and(Session::count())->toBe(1)
        ->and(Session::first()->ip)->toBeNull()
        ->and(HealthPing::count())->toBe(1)
        ->and(ActivitySample::count())->toBe(0)
        ->and($counts['authentication_identity_events'])->toBe(1)
        ->and($counts['other_events'])->toBe(1)
        ->and(DashboardAudit::where('action', 'retention')->first()->detail)->toEqual($counts);
});

it('changes nothing on a dry run', function (): void {
    retentionEstate();

    $counts = new ApplyRetention(dryRun: true)->handle();

    expect(Event::count())->toBe(5)
        ->and($counts['authentication_identity_events'])->toBe(1)
        ->and($counts['event_raw_ips'])->toBe(4)
        ->and(DashboardAudit::where('action', 'retention')->exists())->toBeFalse();
});

it('removes batch rows no event needs any more', function (): void {
    retentionEstate();
    Batch::query()->update(['received_at' => now()->subDays(900)]);

    (new ApplyRetention)->handle();

    // The one batch still holds surviving events, so it stays.
    expect(Batch::count())->toBe(1);
});

it('still blocks event deletes outside the retention job', function (): void {
    retentionEstate();
    (new ApplyRetention)->handle();

    expect(fn () => DB::table('events')->delete())->toThrow(QueryException::class);
});

it('runs from the command line', function (): void {
    retentionEstate();

    $this->artisan('rollcall:retention --dry-run')->expectsOutputToContain('Dry run')->assertSuccessful();
    expect(Event::count())->toBe(5);
});
