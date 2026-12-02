<?php

use App\Models\Batch;
use App\Models\Event;

it('returns 422 with field paths only, never the submitted values', function (): void {
    [$install, $key] = makeInstall();
    $bad = sampleEvent([
        'event' => 'Login Success!',
        'occurred_at' => 'yesterday-ish',
        'ip' => 'not-an-ip-SENTINEL',
        'object_label' => str_repeat('SENTINEL', 40),
    ]);

    $response = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(), $bad]]))
        ->assertStatus(422)
        ->assertJson(['status' => 'invalid']);

    expect($response->json('fields'))->toEqualCanonicalizing([
        'events.1.event', 'events.1.ip', 'events.1.object_label', 'events.1.occurred_at',
    ])->and($response->getContent())->not->toContain('SENTINEL')
        ->and(Batch::count())->toBe(0)
        ->and(Event::count())->toBe(0);
});

it('requires the envelope fields', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/events', $install, $key, ['events' => []])->assertStatus(422);

    expect($response->json('fields'))->toContain('schema', 'sequence', 'sent_at', 'agent_version');
});

it('rejects unknown keys in an event so nothing unexpected is stored', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['post_content' => 'body text'])]]))
        ->assertStatus(422)
        ->assertJson(['fields' => ['events.0']]);
});

it('rejects oversized meta', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['meta' => ['note' => str_repeat('x', 5000)]])]]))
        ->assertStatus(422)
        ->assertJson(['fields' => ['events.0.meta']]);
});

it('rejects more than 500 events in one batch', function (): void {
    [$install, $key] = makeInstall();
    $events = array_map(fn (): array => sampleEvent(), range(1, 501));

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => $events]))
        ->assertStatus(422)
        ->assertJson(['fields' => ['events']]);
});

it('rejects bodies that are not a JSON object', function (string $raw): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, $raw)
        ->assertStatus(422)
        ->assertExactJson(['status' => 'invalid', 'fields' => ['body']]);
})->with(['not json', '[1,2,3]', '""', '{}']);

it('rejects a bad email hash and a bad timestamp format', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent([
        'user_email_hash' => 'someone@example.org',
        'occurred_at' => '2026-09-28 10:00:00',
    ])]]))->assertStatus(422);

    expect($response->json('fields'))->toEqualCanonicalizing(['events.0.occurred_at', 'events.0.user_email_hash']);
});

it('never echoes event content in an accepted response', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent([
        'event' => 'post.published',
        'object_type' => 'post',
        'object_id' => '44',
        'object_label' => 'Visiting Hours Update',
    ])]]))->assertStatus(202);

    expect($response->getContent())
        ->not->toContain('Visiting Hours')
        ->not->toContain('rmarlowe')
        ->not->toContain('198.51.100.7');
});

it('strips forbidden meta keys and counts them on the batch', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent([
        'meta' => ['session' => str_repeat('a', 64), 'content' => 'should not be kept', 'Password' => 'nope'],
    ])]]))->assertStatus(202);

    expect(Event::first()->meta)->toBe(['session' => str_repeat('a', 64)])
        ->and(Batch::find($response->json('batch_id'))->stripped_meta_keys)->toBe(2);
});

it('accepts integer object IDs and stores them as strings', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['object_type' => 'user', 'object_id' => 77])]]))
        ->assertStatus(202);

    expect(Event::first()->object_id)->toBe('77');
});
