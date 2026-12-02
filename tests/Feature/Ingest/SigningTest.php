<?php

use App\Models\Batch;
use App\Models\Event;
use App\Models\Install;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('accepts a correctly signed events batch and stores the event', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]));

    $response->assertStatus(202)->assertJsonStructure(['status', 'batch_id', 'accepted'])->assertJson(['status' => 'accepted', 'accepted' => 1]);

    $batch = Batch::findOrFail($response->json('batch_id'));
    expect($batch->status)->toBe('processed')
        ->and($batch->payload)->toBeNull()
        ->and($batch->body_hash)->toHaveLength(64)
        ->and(Event::count())->toBe(1);

    $event = Event::first();
    expect($event->batch_id)->toBe($batch->id)
        ->and($event->event_class)->toBe('authentication')
        ->and($event->ip_hash)->toHaveLength(64)
        ->and($event->ua_family)->toBe('Safari');
});

it('verifies the signature over the gzip bytes as sent', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]), gzip: true)
        ->assertStatus(202);
});

it('rejects a gzip body signed over the uncompressed JSON', function (): void {
    [$install, $key] = makeInstall();
    $json = json_encode(envelope(1, ['events' => [sampleEvent()]]));
    $gz = gzencode($json);

    $this->call('POST', '/api/v1/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_CONTENT_ENCODING' => 'gzip',
        'HTTP_X_ROLLCALL_INSTALL' => $install->public_id,
        'HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.hash_hmac('sha256', $json, $key),
    ], $gz)->assertStatus(401)->assertExactJson(['status' => 'unauthorized']);
});

it('rejects a bad signature with a bare 401', function (): void {
    [$install] = makeInstall();

    signedPost('/api/v1/events', $install, 'not-the-key', envelope(1, ['events' => [sampleEvent()]]))
        ->assertStatus(401)
        ->assertExactJson(['status' => 'unauthorized']);

    expect(Batch::count())->toBe(0)->and(Event::count())->toBe(0);
});

it('rejects a body changed after signing', function (): void {
    [$install, $key] = makeInstall();
    $raw = json_encode(envelope(1, ['events' => [sampleEvent()]]));
    $signature = hash_hmac('sha256', $raw, $key);
    $tampered = str_replace('rmarlowe', 'rmarlowf', $raw);

    $this->call('POST', '/api/v1/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_ROLLCALL_INSTALL' => $install->public_id,
        'HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.$signature,
    ], $tampered)->assertStatus(401);
});

it('rejects missing or malformed auth headers', function (array $server): void {
    [$install] = makeInstall();
    $server = array_map(fn ($v): string|array => str_replace('{id}', $install->public_id, $v), $server);

    $this->call('POST', '/api/v1/events', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], '{}')
        ->assertStatus(401)
        ->assertExactJson(['status' => 'unauthorized']);
})->with([
    'no headers' => [[]],
    'no signature' => [['HTTP_X_ROLLCALL_INSTALL' => '{id}']],
    'no install' => [['HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.str_repeat('a', 64)]],
    'wrong scheme' => [['HTTP_X_ROLLCALL_INSTALL' => '{id}', 'HTTP_X_ROLLCALL_SIGNATURE' => 'md5='.str_repeat('a', 32)]],
    'uppercase hex' => [['HTTP_X_ROLLCALL_INSTALL' => '{id}', 'HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.str_repeat('A', 64)]],
]);

it('rejects an unknown install', function (): void {
    [, $key] = makeInstall();
    $ghost = new Install(['public_id' => strtolower((string) Str::ulid())]);

    signedPost('/api/v1/events', $ghost, $key, envelope(1, ['events' => []]))->assertStatus(401);
});

it('rejects a disabled install', function (): void {
    [$install, $key] = makeInstall();
    $install->forceFill(['disabled_at' => now()])->save();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]))->assertStatus(401);
});

it('stops accepting the old key after rotation', function (): void {
    [$install, $old] = makeInstall();
    $new = $install->rotateKey();

    signedPost('/api/v1/events', $install, $old, envelope(1, ['events' => []]))->assertStatus(401);
    signedPost('/api/v1/events', $install, $new, envelope(1, ['events' => []]))->assertStatus(202);
});

it('stores the install key encrypted', function (): void {
    [$install, $key] = makeInstall();

    $stored = DB::table('installs')->where('id', $install->id)->value('key');

    expect($stored)->not->toContain($key)->and($install->fresh()->key)->toBe($key);
});

it('refuses bodies over the size cap before checking anything else', function (): void {
    [$install, $key] = makeInstall();
    config(['rollcall.ingest.max_body_bytes' => 100]);

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))
        ->assertStatus(413)
        ->assertExactJson(['status' => 'too_large']);
});

it('refuses encodings other than gzip', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]), headers: ['Content-Encoding' => 'br'])
        ->assertStatus(415)
        ->assertExactJson(['status' => 'unsupported_encoding']);
});

it('refuses gzip that inflates past the cap', function (): void {
    [$install, $key] = makeInstall();
    config(['rollcall.ingest.max_inflated_bytes' => 1000]);
    $body = json_encode(envelope(1, ['events' => [], 'padding' => str_repeat('a', 5000)]));

    signedPost('/api/v1/events', $install, $key, $body, gzip: true)
        ->assertStatus(422)
        ->assertExactJson(['status' => 'invalid', 'fields' => ['body']]);
});

it('does not expose GET, PUT, or DELETE on events', function (string $method): void {
    $this->json($method, '/api/v1/events')->assertStatus(405);
})->with(['GET', 'PUT', 'DELETE', 'PATCH']);

it('disables and re-enables an install from the command line', function (): void {
    [$install, $key] = makeInstall();

    $this->artisan('rollcall:install-disable', ['install' => $install->public_id])->assertSuccessful();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]))->assertStatus(401);

    $this->artisan('rollcall:install-disable', ['install' => $install->public_id, '--enable' => true])->assertSuccessful();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]))->assertStatus(202);
});
