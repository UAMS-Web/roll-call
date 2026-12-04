<?php

use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\User;

/**
 * Ships one old login (40 days, past the reviewer raw-IP window) and one recent post event, and
 * returns the export query string covering both.
 */
function exportFixture(): string
{
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['occurred_at' => now()->subDays(40)->utc()->format('Y-m-d\TH:i:s.u\Z')]),
        sampleEvent(['event' => 'post.published', 'object_type' => 'post', 'object_id' => '42', 'object_label' => '=cmd|calc café']),
    ]]))->assertStatus(202);

    $from = now()->setTimezone('America/Chicago')->subDays(60)->format('Y-m-d');
    $to = now()->setTimezone('America/Chicago')->format('Y-m-d');

    return "from={$from}&to={$to}";
}

function exportFile(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'rollcall-export-');
    file_put_contents($path, $body);

    return $path;
}

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir().'/rollcall-export-*') ?: [] as $path) {
        @unlink($path);
    }
});

it('exports events as JSON with batch hashes and a signed manifest, and audits it', function (): void {
    $query = exportFixture();
    $batch = Batch::first();

    $response = $this->actingAs(User::factory()->create())->get("/reports/export?format=json&{$query}")
        ->assertOk()->assertHeader('Content-Type', 'application/json; charset=UTF-8');
    expect($response->headers->get('Content-Disposition'))->toContain('.json');

    $export = json_decode($response->getContent(), true);
    expect(array_keys($export))->toBe(['manifest', 'signature', 'batches', 'events'])
        ->and($export['batches'])->toBe([['id' => $batch->id, 'body_sha256' => $batch->body_hash, 'events_digest' => $batch->events_digest, 'event_count' => 2]])
        ->and($export['events'])->toHaveCount(2)
        ->and(array_keys($export['events'][0]))->toBe(['occurred_at_utc', 'occurred_central', 'install', 'site', 'person', 'login', 'event', 'class', 'object_type', 'object_id', 'object_label', 'ip', 'ip_class', 'ip_hash', 'city', 'browser', 'batch_id', 'batch_body_sha256', 'batch_events_digest', 'row_hash']);

    $post = $export['events'][1];
    expect($post['event'])->toBe('post.published')
        ->and($post['object_id'])->toBe('42')
        // No spreadsheet apostrophe in JSON: the label is exactly what WordPress sent.
        ->and($post['object_label'])->toBe('=cmd|calc café')
        ->and($post['batch_id'])->toBe($batch->id)
        ->and($post['batch_body_sha256'])->toBe($batch->body_hash)
        ->and($post['batch_events_digest'])->toBe($batch->events_digest)
        ->and($post['row_hash'])->toBe(Event::where('event', 'post.published')->value('row_hash'))
        ->and($export['events'][0]['object_type'])->toBeNull();

    $manifest = json_decode($export['manifest'], true);
    expect($manifest)->toMatchArray(['format' => 'json', 'rows' => 2, 'scope' => 'all', 'batches' => [$batch->id.':'.$batch->body_hash], 'events_digests' => [$batch->id.':'.$batch->events_digest]])
        ->and($manifest['events_sha256'])->toHaveLength(64);

    $audit = DashboardAudit::query()->where('action', 'export')->sole();
    expect($audit->target)->toBe('events:json')
        ->and($audit->detail)->toMatchArray(['rows' => 2, 'events_sha256' => $manifest['events_sha256']]);
});

it('gives a reviewer hashes in place of every IP, even a fresh one, and refuses an auditor', function (): void {
    $query = exportFixture();

    $reviewer = $this->actingAs(User::factory()->role(User::REVIEWER)->create())->get("/reports/export?format=json&{$query}")->assertOk();
    $events = json_decode($reviewer->getContent(), true)['events'];
    expect($events[0]['ip'])->toStartWith('hash ')
        // The post event is minutes old, inside the on-screen 30-day window, and is still masked in an export.
        ->and($events[1]['ip'])->toBe('hash '.substr($events[1]['ip_hash'], 0, 10))
        ->and($events[1]['ip_class'])->not->toBeNull()
        ->and($events[1]['ip_hash'])->toHaveLength(64)
        ->and(substr_count($reviewer->getContent(), '198.51.100.7'))->toBe(0);

    $operator = $this->actingAs(User::factory()->create())->get("/reports/export?format=json&{$query}")->assertOk();
    $operatorEvents = json_decode($operator->getContent(), true)['events'];
    expect($operatorEvents[0]['ip'])->toBe('198.51.100.7')
        ->and($operatorEvents[1]['ip'])->toBe('198.51.100.7');

    $this->actingAs(User::factory()->role(User::AUDITOR)->create())->get("/reports/export?format=json&{$query}")->assertForbidden();
    expect(DashboardAudit::where('action', 'export')->count())->toBe(2);
});

it('verifies an untouched JSON export and rejects an edited one', function (): void {
    $query = exportFixture();
    $body = $this->actingAs(User::factory()->create())->get("/reports/export?format=json&{$query}")->assertOk()->getContent();
    $export = json_decode($body, true);

    $this->artisan('rollcall:verify-export', ['--json' => exportFile($body)])->expectsOutputToContain('none of its 2 rows')->assertSuccessful();

    // Layout does not matter: the same content saved without pretty-printing still verifies.
    $this->artisan('rollcall:verify-export', ['--json' => exportFile(json_encode($export))])->assertSuccessful();

    $edited = $export;
    $edited['events'][1]['object_label'] = 'Something else';
    $this->artisan('rollcall:verify-export', ['--json' => exportFile(json_encode($edited))])->assertFailed();

    $dropped = $export;
    array_pop($dropped['events']);
    $this->artisan('rollcall:verify-export', ['--json' => exportFile(json_encode($dropped))])->assertFailed();

    // A row's hashes are covered by events_sha256. The readable batches list is not, so its digest is checked against the manifest.
    $rehashed = $export;
    $rehashed['events'][1]['row_hash'] = str_repeat('0', 64);
    $this->artisan('rollcall:verify-export', ['--json' => exportFile(json_encode($rehashed))])->assertFailed();
    $listed = $export;
    $listed['batches'][0]['events_digest'] = str_repeat('0', 64);
    $this->artisan('rollcall:verify-export', ['--json' => exportFile(json_encode($listed))])->assertFailed();

    $forged = $export;
    $forged['manifest'] = str_replace('"rows":2', '"rows":1', $forged['manifest']);
    $this->artisan('rollcall:verify-export', ['--json' => exportFile(json_encode($forged))])->assertFailed();

    $this->artisan('rollcall:verify-export', ['--json' => exportFile('not json')])->assertFailed();
    $this->artisan('rollcall:verify-export')->assertFailed();
});

it('takes the midnight that starts a range and leaves the one that ends it', function (): void {
    $this->travelTo('2026-11-01T12:00:00Z');
    [$install, $key] = makeInstall();
    // Central midnight on October 1 is 05:00 UTC, and on October 3 as well.
    $times = ['2026-10-01T05:00:00.000000Z', '2026-10-03T04:59:59.999999Z', '2026-10-03T05:00:00.000000Z', '2026-10-01T04:59:59.999999Z'];
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => array_map(
        fn (string $time): array => sampleEvent(['occurred_at' => $time]),
        $times,
    )]))->assertStatus(202);

    $export = json_decode($this->actingAs(User::factory()->create())->get('/reports/export?format=json&from=2026-10-01&to=2026-10-02')->assertOk()->getContent(), true);

    expect(array_column($export['events'], 'occurred_at_utc'))->toBe(['2026-10-01T05:00:00.000000Z', '2026-10-03T04:59:59.999999Z']);
});
