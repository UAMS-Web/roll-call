<?php

use App\Models\ActivitySample;
use App\Models\Event;
use App\Models\Session;

function census(int $sequence, array $sessions, ?string $takenAt = null, bool $complete = true): array
{
    return envelope($sequence, [
        'census' => ['taken_at' => $takenAt ?? now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'complete' => $complete],
        'sessions' => $sessions,
    ]);
}

it('opens sessions from a census and records an activity sample', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/sessions', $install, $key, census(1, [
        sampleSession(),
        sampleSession(['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => null, 'last_seen_at' => now()->subHour()->utc()->format('Y-m-d\TH:i:s.u\Z')]),
    ]))->assertStatus(202)->assertJsonMissingPath('accepted');

    expect(Session::open()->count())->toBe(2)
        ->and(Session::first()->ua_family)->toBe('Chrome')
        ->and(ActivitySample::first()->open_sessions)->toBe(2)
        ->and(ActivitySample::first()->active_5m)->toBe(1);
});

it('closes sessions missing from the next complete census', function (): void {
    [$install, $key] = makeInstall();
    $keep = sampleSession();
    $gone = sampleSession(['user_id' => 13, 'user_login' => 'tokafor']);

    signedPost('/api/v1/sessions', $install, $key, census(1, [$keep, $gone], now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(2, [$keep]))->assertStatus(202);

    $closed = Session::where('token_hash', $gone['token_hash'])->first();
    expect($closed->ended_at)->not->toBeNull()
        ->and($closed->end_reason)->toBe('destroyed')
        ->and(Session::open()->count())->toBe(1);
});

it('marks the end reason as logout when a logout event names the session', function (): void {
    [$install, $key] = makeInstall();
    $s = sampleSession();

    signedPost('/api/v1/sessions', $install, $key, census(1, [$s], now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['event' => 'logout', 'meta' => ['session' => $s['token_hash']]])]]))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(2, []))->assertStatus(202);

    expect(Session::first()->end_reason)->toBe('logout');
});

it('fixes the end reason when the logout event arrives after the census closed the session', function (): void {
    [$install, $key] = makeInstall();
    $s = sampleSession();

    signedPost('/api/v1/sessions', $install, $key, census(1, [$s], now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(2, []))->assertStatus(202);

    expect(Session::first()->end_reason)->toBe('destroyed');

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['event' => 'logout', 'meta' => ['session' => $s['token_hash']]])]]))->assertStatus(202);
    expect(Session::first()->end_reason)->toBe('logout');
});

it('marks expired sessions as expired', function (): void {
    [$install, $key] = makeInstall();
    $s = sampleSession(['expires_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z')]);

    signedPost('/api/v1/sessions', $install, $key, census(1, [$s], now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(2, []))->assertStatus(202);

    expect(Session::first()->end_reason)->toBe('expired');
});

it('does not close anything on an incomplete census', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/sessions', $install, $key, census(1, [sampleSession()], now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(2, [], complete: false))->assertStatus(202);

    expect(Session::open()->count())->toBe(1);
});

it('does not close anything on a census older than one already applied', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/sessions', $install, $key, census(1, [sampleSession()]))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(2, [], now()->subMinutes(10)->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);

    expect(Session::open()->count())->toBe(1);
});

it('links the login event to the session by token hash, in either arrival order', function (): void {
    [$install, $key] = makeInstall();
    $first = sampleSession();
    $second = sampleSession(['user_id' => 13, 'user_login' => 'tokafor']);

    // Event first, then census.
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['meta' => ['session' => $first['token_hash']]])]]))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, census(1, [$first]))->assertStatus(202);
    // Census first, then event.
    signedPost('/api/v1/sessions', $install, $key, census(2, [$first, $second], now()->addSecond()->utc()->format('Y-m-d\TH:i:s.u\Z')))->assertStatus(202);
    signedPost('/api/v1/events', $install, $key, envelope(2, ['events' => [sampleEvent(['user_id' => 13, 'meta' => ['session' => $second['token_hash']]])]]))->assertStatus(202);

    $ids = Event::orderBy('id')->pluck('id');
    expect(Session::where('token_hash', $first['token_hash'])->value('login_event_id'))->toBe($ids[0])
        ->and(Session::where('token_hash', $second['token_hash'])->value('login_event_id'))->toBe($ids[1]);
});

it('rejects a census with a raw token instead of a hash', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/sessions', $install, $key, census(1, [sampleSession(['token_hash' => 'plain-token-value'])]))
        ->assertStatus(422)
        ->assertJson(['fields' => ['sessions.0.token_hash']]);
});
