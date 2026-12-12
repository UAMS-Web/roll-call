<?php

use App\Jobs\ApplyRetention;
use App\Models\Batch;
use App\Models\Event;
use App\Models\User;
use App\Support\EventDigest;
use App\Support\ExportSigner;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function integrityAt(CarbonInterface $at): string
{
    return $at->utc()->format('Y-m-d\TH:i:s.u\Z');
}

/**
 * Changes stored rows the only way the database allows: as the owner, with the retention flag on.
 */
function asRetention(callable $change): void
{
    $db = DB::connection((string) config('rollcall.owner_connection'));
    $db->transaction(function () use ($db, $change): void {
        $db->statement("select set_config('rollcall.retention', 'on', true)");
        $change($db);
        $db->statement("select set_config('rollcall.retention', 'off', true)");
    });
}

/**
 * One batch sent out of time order: an 800-day-old login, a 200-day-old post edit, a 45-day-old login
 * whose raw IP retention will clear, and two recent events.
 */
function integrityBatch(): Batch
{
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['occurred_at' => integrityAt(now()->subMinutes(5)), 'object_label' => 'recent login']),
        sampleEvent(['occurred_at' => integrityAt(now()->subDays(800)), 'object_label' => 'old login']),
        sampleEvent(['event' => 'post.updated', 'occurred_at' => integrityAt(now()->subDays(200)), 'object_type' => 'post', 'object_id' => '7', 'object_label' => 'old edit', 'meta' => ['zeta' => 1, 'alpha' => ['b' => 2, 'a' => 'é/x']]]),
        sampleEvent(['occurred_at' => integrityAt(now()->subDays(45)), 'ip' => '198.51.100.45', 'object_label' => 'ip to hash']),
        sampleEvent(['event' => 'post.published', 'occurred_at' => integrityAt(now()->subDays(2)), 'object_type' => 'post', 'object_id' => '8', 'object_label' => 'new post']),
    ]]))->assertStatus(202);

    return Batch::query()->where('install_id', $install->id)->sole();
}

it('hashes every row and digests the batch at ingest', function (): void {
    $batch = integrityBatch();
    $events = Event::query()->orderBy('batch_position')->get();

    // Positions are the order the agent sent, not the oldest-first order the job processes in.
    expect($events->pluck('object_label')->all())->toBe(['recent login', 'old login', 'old edit', 'ip to hash', 'new post'])
        ->and($events->pluck('batch_position')->all())->toBe([0, 1, 2, 3, 4]);

    // Each stored hash recomputes from the row as the database returns it (jsonb key order, trimmed timestamps).
    foreach (DB::table('events')->get() as $row) {
        expect($row->row_hash)->toBe(EventDigest::rowHash($row));
    }

    $index = EventDigest::index($batch->id);
    expect($batch->event_count)->toBe(5)
        ->and($batch->row_index)->toBe($index)
        ->and($batch->events_digest)->toBe(EventDigest::batchDigest($index))
        ->and($index[2][1])->toBe('content')
        ->and($index[2][3])->toBe($events[2]->row_hash);
});

it('leaves an event resent in a later batch to the batch that stored it', function (): void {
    [$install, $key] = makeInstall();
    $event = sampleEvent();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [$event]]))->assertStatus(202);
    signedPost('/api/v1/events', $install, $key, envelope(2, ['events' => [sampleEvent(), $event]]))->assertStatus(202);

    [$first, $second] = Batch::query()->orderBy('sequence')->get();
    expect($first->event_count)->toBe(1)
        ->and($second->event_count)->toBe(1)
        ->and($second->row_index[0][0])->toBe(0);

    $this->artisan('rollcall:verify-integrity')->expectsOutputToContain('2 batches: 2 ok')->assertSuccessful();
});

it('reports ok for untouched batches, also after retention clears a raw IP', function (): void {
    integrityBatch();
    asRetention(fn ($db) => $db->update("update events set ip = null where object_label = 'ip to hash'"));

    expect(Event::where('object_label', 'ip to hash')->value('ip'))->toBeNull();
    $this->artisan('rollcall:verify-integrity')
        ->expectsOutputToContain('1 batches: 1 ok')
        ->expectsOutputToContain('Valid:')
        ->assertSuccessful();
});

it('reports ok for a batch whose meta holds whole numbers written as decimals', function (): void {
    [$install, $key] = makeInstall();
    $body = (string) json_encode(envelope(1, ['events' => [sampleEvent(['meta' => ['k' => 'v']])]]));
    // As an agent might send them: JSON that PHP reads as floats, which the database stores as integers.
    $sent = str_replace('"meta":{"k"', '"meta":{"big":1e18,"zero":-0.0,"whole":2.0,"huge":1e19,"part":0.1,"k"', $body);
    expect($sent)->not->toBe($body);
    signedPost('/api/v1/events', $install, $key, $sent)->assertStatus(202);

    // The job reads the batch back from jsonb by id, so the row hash sees the numbers as stored.
    expect(json_decode((string) DB::table('events')->value('meta'), true)['big'])->toBe(1000000000000000000);
    $this->artisan('rollcall:verify-integrity')->expectsOutputToContain('1 batches: 1 ok')->assertSuccessful();
});

it('reports a row edited through the owner login as edited', function (): void {
    integrityBatch();
    $id = Event::where('object_label', 'new post')->value('id');

    asRetention(fn ($db) => $db->update("update events set object_label = 'Changed title' where id = ?", [$id]));

    $this->artisan('rollcall:verify-integrity')
        ->expectsOutputToContain('changed or added events '.$id)
        ->expectsOutputToContain('1 edited')
        ->assertFailed();
});

it('reports a row added to a batch afterward as edited', function (): void {
    $batch = integrityBatch();
    $copy = (array) DB::table('events')->where('object_label', 'new post')->first();
    unset($copy['id']);
    $copy['event_uuid'] = '0e9f8a7b-6c5d-4e3f-8a1b-2c3d4e5f6a7b';
    $copy['batch_position'] = 9;
    $copy['row_hash'] = EventDigest::rowHash($copy);
    $added = DB::table('events')->insertGetId($copy);

    $this->artisan('rollcall:verify-integrity', ['--batch' => $batch->id])
        ->expectsOutputToContain('changed or added events '.$added)
        ->assertFailed();
});

it('reports rows removed by retention as pruned, and an early deletion as edited', function (): void {
    $batch = integrityBatch();

    $counts = (new ApplyRetention)->handle();
    expect($counts['authentication_identity_events'] + $counts['other_events'])->toBe(2)
        ->and($counts['event_raw_ips'])->toBe(1)
        ->and(Event::count())->toBe(3);

    $this->artisan('rollcall:verify-integrity')
        ->expectsOutputToContain('2 of 5 rows removed after their retention period')
        ->expectsOutputToContain('1 pruned by retention')
        ->assertSuccessful();

    $position = Event::where('object_label', 'new post')->value('batch_position');
    asRetention(fn ($db) => $db->delete("delete from events where object_label = 'new post'"));

    $this->artisan('rollcall:verify-integrity', ['--batch' => $batch->id])
        ->expectsOutputToContain('deleted before their retention period: positions '.$position)
        ->assertFailed();
});

it('reports a rewritten batch index as edited', function (): void {
    integrityBatch();

    // The app login cannot touch a sealed digest or index.
    expect(fn () => DB::transaction(fn () => Batch::query()->firstOrFail()->forceFill(['events_digest' => str_repeat('0', 64)])->save()))
        ->toThrow(QueryException::class, 'sealed');

    // The owner can drop the seal; a forged index then disagrees with the digest.
    DB::unprepared('ALTER TABLE batches DISABLE TRIGGER batches_sealed');
    DB::table('batches')->update(['row_index' => json_encode([[0, 'authentication', integrityAt(now()->subDays(900)), str_repeat('a', 64)]])]);
    DB::unprepared('ALTER TABLE batches ENABLE TRIGGER batches_sealed');

    $this->artisan('rollcall:verify-integrity')
        ->expectsOutputToContain('the batch index no longer matches its digest')
        ->assertFailed();
});

it('reports an index entry it cannot read as edited and still checks the other batches', function (): void {
    $first = integrityBatch();
    integrityBatch();
    $index = $first->row_index;
    // Position 0 swapped for an empty array, which a bare integer cast reads as 0 again.
    $index[0][0] = [];

    DB::unprepared('ALTER TABLE batches DISABLE TRIGGER batches_sealed');
    DB::table('batches')->where('id', $first->id)->update(['row_index' => json_encode($index)]);
    DB::unprepared('ALTER TABLE batches ENABLE TRIGGER batches_sealed');

    $this->artisan('rollcall:verify-integrity')
        ->expectsOutputToContain('2 batches: 1 ok, 0 pruned by retention, 0 unhashed (before digests), 1 edited.')
        ->assertFailed();
});

it('reports rows stored before digests as unhashed without failing', function (): void {
    [$install] = makeInstall();
    $batch = Batch::create([
        'install_id' => $install->id, 'stream' => 'events', 'sequence' => 1, 'body_hash' => str_repeat('b', 64),
        'signature' => str_repeat('c', 64), 'item_count' => 1, 'received_at' => now()->subDays(3), 'status' => 'processed',
    ]);
    DB::table('events')->insert([
        'event_uuid' => '5d1c2b3a-4f5e-4a6b-8c7d-9e0f1a2b3c4d', 'install_id' => $install->id, 'site_id' => $install->site(1)->id,
        'batch_id' => $batch->id, 'event' => 'login.success', 'event_class' => 'authentication',
        'occurred_at' => now()->subDays(3), 'received_at' => now()->subDays(3), 'ip' => '203.0.113.5', 'ip_class' => 'unknown',
    ]);
    integrityBatch();

    $this->artisan('rollcall:verify-integrity')
        ->expectsOutputToContain('1 rows stored before integrity digests')
        ->expectsOutputToContain('2 batches: 1 ok, 0 pruned by retention, 1 unhashed')
        ->assertSuccessful();
});

it('limits the check to one batch or a start date', function (): void {
    $batch = integrityBatch();

    $this->artisan('rollcall:verify-integrity', ['--batch' => strtoupper($batch->id)])->expectsOutputToContain('1 batches: 1 ok')->assertSuccessful();
    $this->artisan('rollcall:verify-integrity', ['--batch' => '01zzzzzzzzzzzzzzzzzzzzzzzz'])->expectsOutputToContain('No events batch with that ID')->assertFailed();
    $this->artisan('rollcall:verify-integrity', ['--since' => now()->addDay()->format('Y-m-d')])->expectsOutputToContain('No events batches to check')->assertSuccessful();
    $this->artisan('rollcall:verify-integrity', ['--since' => 'not a date'])->assertFailed();
});

it('still verifies a JSON export made before digests existed', function (): void {
    integrityBatch();
    $from = now()->setTimezone('America/Chicago')->subDays(900)->format('Y-m-d');
    $to = now()->setTimezone('America/Chicago')->format('Y-m-d');
    $export = $this->actingAs(User::factory()->create())->get("/reports/export?format=json&from={$from}&to={$to}")->assertOk()->json();

    // Rebuild it the way the hub wrote it before this change: no digest columns, no events_digests.
    $rows = array_map(fn (array $r): array => array_diff_key($r, ['batch_events_digest' => 1, 'row_hash' => 1]), $export['events']);
    $manifest = json_decode($export['manifest'], true);
    unset($manifest['events_digests']);
    $manifest['events_sha256'] = ExportSigner::rowsHash($rows);
    $text = (string) json_encode($manifest, JSON_UNESCAPED_SLASHES);
    $old = ['manifest' => $text, 'signature' => ExportSigner::sign($text), 'batches' => array_map(fn (array $b): array => ['id' => $b['id'], 'body_sha256' => $b['body_sha256']], $export['batches']), 'events' => $rows];

    $path = tempnam(sys_get_temp_dir(), 'rollcall-export-');
    file_put_contents($path, json_encode($old));
    $this->artisan('rollcall:verify-export', ['--json' => $path])->expectsOutputToContain('none of its 5 rows')->assertSuccessful();
    @unlink($path);
});
