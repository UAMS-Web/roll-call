<?php

use App\Models\Account;
use App\Models\Batch;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Install;
use App\Models\Session;
use Illuminate\Support\Str;

// A blank string is skipped by every rule that is not implicit, so before #62 it reached the jobs as it was.

/**
 * A complete body for one stream, with every optional field filled in.
 *
 * @return array<string, mixed>
 */
function completeBody(string $stream): array
{
    $now = now()->utc()->format('Y-m-d\TH:i:s.u\Z');

    return match ($stream) {
        'events' => ['events' => [sampleEvent()]],
        'sessions' => ['census' => ['taken_at' => $now, 'complete' => true], 'sessions' => [sampleSession()]],
        'accounts' => [
            'roster' => ['id' => (string) Str::uuid(), 'taken_at' => $now, 'page' => 1, 'pages' => 1],
            'accounts' => [[
                'user_id' => 12, 'user_login' => 'rmarlowe', 'display_name' => 'Rae Marlowe',
                'user_email_hash' => str_repeat('a', 64), 'registered_at' => $now, 'last_login_at' => $now,
                'roles_by_blog' => ['1' => ['editor']], 'is_super_admin' => false, 'unfiltered_html_blogs' => [1],
                'app_passwords' => ['count' => 1, 'last_used_at' => $now],
            ]],
        ],
        'health' => ['multisite' => false, 'queue_depth' => 0, 'sites' => [['blog_id' => 1, 'name' => 'Clinic', 'url' => 'https://clinic.example.org']]],
    };
}

dataset('optional fields', function () {
    $fields = [
        'events' => ['user_id', 'user_login', 'user_email_hash', 'roles', 'ip', 'user_agent', 'request_id', 'actor_id', 'object_type', 'object_id', 'object_label', 'meta'],
        'sessions' => ['user_login', 'user_email_hash', 'roles_by_blog', 'is_super_admin', 'login_at', 'expires_at', 'ip', 'user_agent', 'last_seen_at'],
        'accounts' => ['user_login', 'display_name', 'user_email_hash', 'registered_at', 'last_login_at', 'roles_by_blog', 'is_super_admin', 'unfiltered_html_blogs', 'app_passwords', 'app_passwords.count', 'app_passwords.last_used_at'],
    ];

    foreach ($fields as $stream => $names) {
        foreach ($names as $name) {
            yield "$stream $name" => [$stream, "$stream.0.$name"];
        }
    }

    foreach (['wp_version', 'php_version', 'oldest_queued_at', 'last_ship_at', 'last_error', 'blocklist_version', 'disabled_classes', 'sites.0.name', 'sites.0.url'] as $name) {
        yield "health $name" => ['health', $name];
    }
});

it('accepts a blank, null, or omitted optional field and processes the batch', function (string $stream, string $path): void {
    [$install, $key] = makeInstall();
    $sequence = 0;

    foreach (['blank' => '', 'spaces' => '   ', 'null' => null, 'omitted' => false] as $form => $value) {
        $body = completeBody($stream);
        if ($form === 'omitted') {
            data_forget($body, $path);
        } else {
            data_set($body, $path, $value);
        }

        signedPost('/api/v1/'.$stream, $install, $key, envelope(++$sequence, $body))->assertStatus(202);

        expect(Batch::latest('id')->firstOrFail()->status)->toBe('processed', $form);
    }
})->with('optional fields');

dataset('values that cannot be blank', [
    'events list' => ['events', 'events'],
    'sessions list' => ['sessions', 'sessions'],
    'accounts list' => ['accounts', 'accounts'],
    'sites list' => ['health', 'sites'],
    'event row' => ['events', 'events.0'],
    'required event id' => ['events', 'events.0.event_id'],
    'required token hash' => ['sessions', 'sessions.0.token_hash'],
]);

it('refuses a blank where a value is needed, naming the field, and stores nothing', function (string $stream, string $path): void {
    [$install, $key] = makeInstall();
    $body = completeBody($stream);
    data_set($body, $path, '');

    $response = signedPost('/api/v1/'.$stream, $install, $key, envelope(1, $body));

    $response->assertStatus(422);
    expect($response->json('fields'))->toContain($path)
        ->and(Batch::count())->toBe(0);
})->with('values that cannot be blank');

it('stores a blank as nothing rather than as a value', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['object_label' => '', 'roles' => '', 'user_id' => ''])]]))->assertStatus(202);
    signedPost('/api/v1/sessions', $install, $key, envelope(1, ['census' => completeBody('sessions')['census'], 'sessions' => [
        sampleSession(['login_at' => '', 'user_email_hash' => '']),
        sampleSession(['user_id' => 13, 'user_login' => 'tokafor', 'user_email_hash' => '']),
    ]]))->assertStatus(202);
    signedPost('/api/v1/health', $install, $key, envelope(1, ['multisite' => false, 'queue_depth' => 0, 'sites' => [], 'oldest_queued_at' => '', 'disabled_classes' => '']))->assertStatus(202);

    $event = Event::firstOrFail();
    expect($event->object_label)->toBeNull()
        ->and($event->wp_user_id)->toBeNull()
        ->and($event->roles)->toBe([])
        // A blank time is unknown, not now.
        ->and(Session::where('user_login', 'rmarlowe')->firstOrFail()->login_at)->toBeNull()
        // A blank email hash joins nobody: two accounts stay two people.
        ->and(Account::distinct()->count('identity_id'))->toBe(2)
        ->and(Install::findOrFail($install->id)->oldest_queued_at)->toBeNull()
        ->and(Install::findOrFail($install->id)->disabled_classes)->toBeNull()
        ->and(HealthPing::count())->toBe(1);
});

it('drops a blank entry from a list of values and keeps the rest', function (): void {
    [$install, $key] = makeInstall();
    $accounts = completeBody('accounts');
    data_set($accounts, 'accounts.0.unfiltered_html_blogs', ['', 3]);

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['event' => 'user.added_to_site', 'roles' => ['']]), sampleEvent(['roles' => ['', 'editor']])]]))->assertStatus(202);
    signedPost('/api/v1/accounts', $install, $key, envelope(1, $accounts))->assertStatus(202);
    signedPost('/api/v1/health', $install, $key, envelope(1, ['multisite' => false, 'queue_depth' => 0, 'sites' => [], 'disabled_classes' => ['', 'content']]))->assertStatus(202);

    expect(Event::orderBy('id')->get()->pluck('roles')->all())->toBe([[], ['editor']])
        // Not blog 0, which is what a blank cast to a number would store.
        ->and(Account::where('wp_user_id', 12)->whereNotNull('unfiltered_html_blogs')->firstOrFail()->unfiltered_html_blogs)->toBe([3])
        ->and(Install::findOrFail($install->id)->disabled_classes)->toBe(['content']);
});

it('refuses an object holding only a blank where a list is expected', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['roles' => ['x' => '']])]]))->assertStatus(422);

    expect(Batch::count())->toBe(0);
});

it('leaves a blank inside meta as it was sent', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['meta' => ['from' => '', 'to' => 'editor']])]]))->assertStatus(202);

    expect(Event::firstOrFail()->meta)->toMatchArray(['from' => '', 'to' => 'editor']);
});
