<?php

use App\Models\Batch;
use App\Models\Event;

it('answers 409 duplicate with the original batch ID when the same body arrives twice', function (): void {
    [$install, $key] = makeInstall();
    $body = envelope(1, ['events' => [sampleEvent()]]);

    $first = signedPost('/api/v1/events', $install, $key, $body)->assertStatus(202);
    signedPost('/api/v1/events', $install, $key, $body)
        ->assertStatus(409)
        ->assertExactJson(['status' => 'replay', 'reason' => 'duplicate', 'batch_id' => $first->json('batch_id')]);

    expect(Batch::count())->toBe(1)->and(Event::count())->toBe(1);
});

it('answers 409 stale_sequence for a new body with a sequence already used', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(5, ['events' => [sampleEvent()]]))->assertStatus(202);

    signedPost('/api/v1/events', $install, $key, envelope(5, ['events' => [sampleEvent()]]))
        ->assertStatus(409)
        ->assertExactJson(['status' => 'replay', 'reason' => 'stale_sequence', 'last_sequence' => 5]);

    signedPost('/api/v1/events', $install, $key, envelope(3, ['events' => [sampleEvent()]]))
        ->assertStatus(409)
        ->assertJson(['reason' => 'stale_sequence', 'last_sequence' => 5]);

    expect(Event::count())->toBe(1);
});

it('allows gaps in the sequence', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]))->assertStatus(202);
    signedPost('/api/v1/events', $install, $key, envelope(9, ['events' => []]))->assertStatus(202);
});

it('counts sequences per install and per stream', function (): void {
    [$a, $keyA] = makeInstall();
    [$b, $keyB] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);

    signedPost('/api/v1/events', $a, $keyA, envelope(7, ['events' => []]))->assertStatus(202);
    signedPost('/api/v1/events', $b, $keyB, envelope(1, ['events' => []]))->assertStatus(202);
    signedPost('/api/v1/sessions', $a, $keyA, envelope(1, ['census' => ['taken_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'complete' => true], 'sessions' => []]))->assertStatus(202);
});

it('ignores an event_id it already has, so a resend after a lost response adds nothing', function (): void {
    [$install, $key] = makeInstall();
    $event = sampleEvent();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [$event]]))->assertStatus(202);
    // Same rows, new sent_at and sequence: what the agent does after a 409 stale_sequence.
    signedPost('/api/v1/events', $install, $key, envelope(2, ['events' => [$event, sampleEvent()]]))->assertStatus(202);

    expect(Event::count())->toBe(2);
});

it('does not let one install replay into another', function (): void {
    [$a, $keyA] = makeInstall();
    [$b] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);

    // Correct signature for A, but claiming to be B.
    signedPost('/api/v1/events', $b, $keyA, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(401);
});
