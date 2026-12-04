<?php

use App\Ingest\Rules;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/*
| One row for each rule in the four ingest tables that some input depends on: the field is set to the
| named input, and the row says whether the named key is refused. Removing the rule flips the answer.
*/

/**
 * A body each stream accepts.
 *
 * @return array<string, mixed>
 */
function acceptedBody(string $stream): array
{
    $at = '2026-01-02T03:04:05Z';
    $hex = str_repeat('a', 64);
    $uuid = '0b8f6c2e-5f0a-4c53-9a53-3e2f8a1d9b10';

    return ['schema' => 1, 'sequence' => 1, 'sent_at' => $at, 'agent_version' => '0.1.0'] + match ($stream) {
        'events' => ['events' => [['event_id' => $uuid, 'blog_id' => 1, 'event' => 'login.success', 'occurred_at' => $at, 'roles' => ['editor'], 'meta' => []]]],
        'sessions' => ['census' => ['taken_at' => $at, 'complete' => true], 'sessions' => [['user_id' => 1, 'token_hash' => $hex]]],
        'accounts' => ['roster' => ['id' => $uuid, 'taken_at' => $at, 'page' => 1, 'pages' => 1], 'accounts' => [['user_id' => 1, 'unfiltered_html_blogs' => [1], 'app_passwords' => ['count' => 1]]]],
        'health' => ['multisite' => false, 'queue_depth' => 0, 'disabled_classes' => ['platform', 'content'], 'sites' => [['blog_id' => 1]]],
    };
}

/**
 * The body with one field set to the named input.
 *
 * @return array<string, mixed>
 */
function bodyWith(string $stream, string $path, string $input): array
{
    $body = acceptedBody($stream);

    if ($input === 'missing') {
        Arr::forget($body, $path);

        return $body;
    }

    $current = Arr::get($body, $path);
    $rows = (int) match ($path) {
        'events' => 501,
        'sessions', 'sites' => 5001,
        'accounts' => 1001,
        default => 0,
    };

    Arr::set($body, $path, match ($input) {
        'null' => null,
        'true' => true,
        'false' => false,
        'zero' => 0,
        'one' => 1,
        'string zero' => '0',
        'negative' => -1,
        'int 2' => 2,
        'int 5' => 5,
        'int 1001' => 1001,
        'float string' => '1.0',
        'decimal' => 1.5,
        'letters' => 'abc',
        'empty array' => [],
        'list' => ['a'],
        'object' => ['x' => 'a'],
        'array of int' => [1],
        'long 33' => str_repeat('a', 33),
        'long 61' => str_repeat('a', 61),
        'long 65' => str_repeat('a', 65),
        'long 251' => str_repeat('a', 251),
        'long 256' => str_repeat('a', 256),
        'long 513' => str_repeat('a', 513),
        'long 2001' => str_repeat('a', 2001),
        'bad timestamp' => '2026-13-45T03:04:05Z',
        'no zone' => '2026-01-02T03:04:05',
        'unpadded' => '2026-1-2T3:4:5Z',
        'spaced timestamp' => '2026-01-02 03:04:05',
        'offset timestamp' => '2026-01-02T03:04:05+05:00',
        'unknown key' => (array) $current + ['surprise' => 'x'],
        '21 items' => array_fill(0, 21, 'editor'),
        'keyed' => ['x' => 'content'],
        'repeated' => 'content',
        '4 classes' => ['content', 'platform', 'integration', 'content'],
        'too many' => array_fill(0, $rows, Arr::get($body, $path.'.0')),
        'keyed rows' => ['x' => Arr::get($body, $path.'.0')],
    });

    return $body;
}

it('accepts the body each dataset row starts from', function (string $stream): void {
    expect(Validator::make(acceptedBody($stream), Rules::$stream())->errors()->toArray())->toBe([]);
})->with(['events', 'sessions', 'accounts', 'health']);

it('holds each field to its rules', function (string $stream, string $path, string $input, string $key, bool $refused): void {
    $errors = Validator::make(bodyWith($stream, $path, $input), Rules::$stream())->errors();

    expect($errors->has($key))->toBe($refused);
})->with([
    ['events', 'schema', 'missing', 'schema', true],
    ['events', 'schema', 'zero', 'schema', true],
    ['events', 'sequence', 'missing', 'sequence', true],
    ['events', 'sequence', 'zero', 'sequence', true],
    ['events', 'sent_at', 'missing', 'sent_at', true],
    ['events', 'sent_at', 'no zone', 'sent_at', true],
    ['events', 'sent_at', 'bad timestamp', 'sent_at', true],
    ['events', 'agent_version', 'missing', 'agent_version', true],
    ['events', 'agent_version', 'true', 'agent_version', true],
    ['events', 'agent_version', 'long 33', 'agent_version', true],
    ['events', 'events', 'missing', 'events', true],
    ['events', 'events', 'object', 'events', true],
    ['events', 'events', 'too many', 'events', true],
    ['events', 'events.0', 'null', 'events.0', true],
    ['events', 'events.0.event_id', 'missing', 'events.0.event_id', true],
    ['events', 'events.0.event_id', 'true', 'events.0.event_id', true],
    ['events', 'events.0.blog_id', 'missing', 'events.0.blog_id', true],
    ['events', 'events.0.blog_id', 'zero', 'events.0.blog_id', true],
    ['events', 'events.0.event', 'missing', 'events.0.event', true],
    ['events', 'events.0.event', 'decimal', 'events.0.event', true],
    ['events', 'events.0.event', 'long 65', 'events.0.event', true],
    ['events', 'events.0.occurred_at', 'missing', 'events.0.occurred_at', true],
    ['events', 'events.0.occurred_at', 'no zone', 'events.0.occurred_at', true],
    ['events', 'events.0.occurred_at', 'bad timestamp', 'events.0.occurred_at', true],
    ['events', 'events.0.user_id', 'null', 'events.0.user_id', false],
    ['events', 'events.0.user_id', 'false', 'events.0.user_id', true],
    ['events', 'events.0.user_id', 'negative', 'events.0.user_id', true],
    ['events', 'events.0.user_login', 'null', 'events.0.user_login', false],
    ['events', 'events.0.user_login', 'true', 'events.0.user_login', true],
    ['events', 'events.0.user_login', 'long 61', 'events.0.user_login', true],
    ['events', 'events.0.user_email_hash', 'null', 'events.0.user_email_hash', false],
    ['events', 'events.0.user_email_hash', 'float string', 'events.0.user_email_hash', true],
    ['events', 'events.0.roles', 'null', 'events.0.roles', false],
    ['events', 'events.0.roles', 'object', 'events.0.roles', true],
    ['events', 'events.0.roles', '21 items', 'events.0.roles', true],
    ['events', 'events.0.roles.0', 'null', 'events.0.roles.0', true],
    ['events', 'events.0.roles.0', 'long 65', 'events.0.roles.0', true],
    ['events', 'events.0.ip', 'null', 'events.0.ip', false],
    ['events', 'events.0.ip', 'true', 'events.0.ip', true],
    ['events', 'events.0.user_agent', 'null', 'events.0.user_agent', false],
    ['events', 'events.0.user_agent', 'true', 'events.0.user_agent', true],
    ['events', 'events.0.user_agent', 'long 513', 'events.0.user_agent', true],
    ['events', 'events.0.request_id', 'null', 'events.0.request_id', false],
    ['events', 'events.0.request_id', 'true', 'events.0.request_id', true],
    ['events', 'events.0.request_id', 'long 65', 'events.0.request_id', true],
    ['events', 'events.0.actor_id', 'null', 'events.0.actor_id', false],
    ['events', 'events.0.actor_id', 'false', 'events.0.actor_id', true],
    ['events', 'events.0.actor_id', 'negative', 'events.0.actor_id', true],
    ['events', 'events.0.object_type', 'null', 'events.0.object_type', false],
    ['events', 'events.0.object_type', 'true', 'events.0.object_type', true],
    ['events', 'events.0.object_type', 'long 33', 'events.0.object_type', true],
    ['events', 'events.0.object_id', 'long 65', 'events.0.object_id', true],
    ['events', 'events.0.object_label', 'null', 'events.0.object_label', false],
    ['events', 'events.0.object_label', 'true', 'events.0.object_label', true],
    ['events', 'events.0.object_label', 'long 256', 'events.0.object_label', true],
    ['events', 'events.0.meta', 'null', 'events.0.meta', false],
    ['events', 'events.0.meta', 'true', 'events.0.meta', true],
    ['sessions', 'schema', 'missing', 'schema', true],
    ['sessions', 'schema', 'zero', 'schema', true],
    ['sessions', 'sequence', 'missing', 'sequence', true],
    ['sessions', 'sequence', 'zero', 'sequence', true],
    ['sessions', 'sent_at', 'missing', 'sent_at', true],
    ['sessions', 'sent_at', 'no zone', 'sent_at', true],
    ['sessions', 'sent_at', 'bad timestamp', 'sent_at', true],
    ['sessions', 'agent_version', 'missing', 'agent_version', true],
    ['sessions', 'agent_version', 'true', 'agent_version', true],
    ['sessions', 'agent_version', 'long 33', 'agent_version', true],
    ['sessions', 'census', 'missing', 'census', true],
    ['sessions', 'census', 'true', 'census', true],
    ['sessions', 'census.taken_at', 'missing', 'census.taken_at', true],
    ['sessions', 'census.taken_at', 'no zone', 'census.taken_at', true],
    ['sessions', 'census.taken_at', 'bad timestamp', 'census.taken_at', true],
    ['sessions', 'census.complete', 'missing', 'census.complete', true],
    ['sessions', 'census.complete', 'negative', 'census.complete', true],
    ['sessions', 'sessions', 'missing', 'sessions', true],
    ['sessions', 'sessions', 'object', 'sessions', true],
    ['sessions', 'sessions', 'too many', 'sessions', true],
    ['sessions', 'sessions.0', 'null', 'sessions.0', true],
    ['sessions', 'sessions.0.user_id', 'missing', 'sessions.0.user_id', true],
    ['sessions', 'sessions.0.user_id', 'zero', 'sessions.0.user_id', true],
    ['sessions', 'sessions.0.user_login', 'null', 'sessions.0.user_login', false],
    ['sessions', 'sessions.0.user_login', 'true', 'sessions.0.user_login', true],
    ['sessions', 'sessions.0.user_login', 'long 61', 'sessions.0.user_login', true],
    ['sessions', 'sessions.0.user_email_hash', 'null', 'sessions.0.user_email_hash', false],
    ['sessions', 'sessions.0.user_email_hash', 'float string', 'sessions.0.user_email_hash', true],
    ['sessions', 'sessions.0.roles_by_blog', 'null', 'sessions.0.roles_by_blog', false],
    ['sessions', 'sessions.0.roles_by_blog', 'true', 'sessions.0.roles_by_blog', true],
    ['sessions', 'sessions.0.is_super_admin', 'null', 'sessions.0.is_super_admin', false],
    ['sessions', 'sessions.0.is_super_admin', 'negative', 'sessions.0.is_super_admin', true],
    ['sessions', 'sessions.0.token_hash', 'missing', 'sessions.0.token_hash', true],
    ['sessions', 'sessions.0.token_hash', 'float string', 'sessions.0.token_hash', true],
    ['sessions', 'sessions.0.login_at', 'null', 'sessions.0.login_at', false],
    ['sessions', 'sessions.0.login_at', 'no zone', 'sessions.0.login_at', true],
    ['sessions', 'sessions.0.login_at', 'bad timestamp', 'sessions.0.login_at', true],
    ['sessions', 'sessions.0.expires_at', 'null', 'sessions.0.expires_at', false],
    ['sessions', 'sessions.0.expires_at', 'no zone', 'sessions.0.expires_at', true],
    ['sessions', 'sessions.0.expires_at', 'bad timestamp', 'sessions.0.expires_at', true],
    ['sessions', 'sessions.0.ip', 'null', 'sessions.0.ip', false],
    ['sessions', 'sessions.0.ip', 'true', 'sessions.0.ip', true],
    ['sessions', 'sessions.0.user_agent', 'null', 'sessions.0.user_agent', false],
    ['sessions', 'sessions.0.user_agent', 'true', 'sessions.0.user_agent', true],
    ['sessions', 'sessions.0.user_agent', 'long 513', 'sessions.0.user_agent', true],
    ['sessions', 'sessions.0.last_seen_at', 'null', 'sessions.0.last_seen_at', false],
    ['sessions', 'sessions.0.last_seen_at', 'no zone', 'sessions.0.last_seen_at', true],
    ['sessions', 'sessions.0.last_seen_at', 'bad timestamp', 'sessions.0.last_seen_at', true],
    ['accounts', 'schema', 'missing', 'schema', true],
    ['accounts', 'schema', 'zero', 'schema', true],
    ['accounts', 'sequence', 'missing', 'sequence', true],
    ['accounts', 'sequence', 'zero', 'sequence', true],
    ['accounts', 'sent_at', 'missing', 'sent_at', true],
    ['accounts', 'sent_at', 'no zone', 'sent_at', true],
    ['accounts', 'sent_at', 'bad timestamp', 'sent_at', true],
    ['accounts', 'agent_version', 'missing', 'agent_version', true],
    ['accounts', 'agent_version', 'true', 'agent_version', true],
    ['accounts', 'agent_version', 'long 33', 'agent_version', true],
    ['accounts', 'roster', 'missing', 'roster', true],
    ['accounts', 'roster', 'true', 'roster', true],
    ['accounts', 'roster.id', 'missing', 'roster.id', true],
    ['accounts', 'roster.id', 'true', 'roster.id', true],
    ['accounts', 'roster.taken_at', 'missing', 'roster.taken_at', true],
    ['accounts', 'roster.taken_at', 'no zone', 'roster.taken_at', true],
    ['accounts', 'roster.taken_at', 'bad timestamp', 'roster.taken_at', true],
    ['accounts', 'roster.page', 'missing', 'roster.page', true],
    ['accounts', 'roster.page', 'zero', 'roster.page', true],
    ['accounts', 'roster.page', 'true', 'roster.page', true],
    ['accounts', 'roster.pages', 'missing', 'roster.pages', true],
    ['accounts', 'roster.pages', 'zero', 'roster.pages', true],
    ['accounts', 'roster.pages', 'int 1001', 'roster.pages', true],
    ['accounts', 'accounts', 'missing', 'accounts', true],
    ['accounts', 'accounts', 'object', 'accounts', true],
    ['accounts', 'accounts', 'too many', 'accounts', true],
    ['accounts', 'accounts.0', 'null', 'accounts.0', true],
    ['accounts', 'accounts.0.user_id', 'missing', 'accounts.0.user_id', true],
    ['accounts', 'accounts.0.user_id', 'zero', 'accounts.0.user_id', true],
    ['accounts', 'accounts.0.user_login', 'null', 'accounts.0.user_login', false],
    ['accounts', 'accounts.0.user_login', 'true', 'accounts.0.user_login', true],
    ['accounts', 'accounts.0.user_login', 'long 61', 'accounts.0.user_login', true],
    ['accounts', 'accounts.0.display_name', 'null', 'accounts.0.display_name', false],
    ['accounts', 'accounts.0.display_name', 'true', 'accounts.0.display_name', true],
    ['accounts', 'accounts.0.display_name', 'long 251', 'accounts.0.display_name', true],
    ['accounts', 'accounts.0.user_email_hash', 'null', 'accounts.0.user_email_hash', false],
    ['accounts', 'accounts.0.user_email_hash', 'float string', 'accounts.0.user_email_hash', true],
    ['accounts', 'accounts.0.registered_at', 'null', 'accounts.0.registered_at', false],
    ['accounts', 'accounts.0.registered_at', 'no zone', 'accounts.0.registered_at', true],
    ['accounts', 'accounts.0.registered_at', 'bad timestamp', 'accounts.0.registered_at', true],
    ['accounts', 'accounts.0.last_login_at', 'null', 'accounts.0.last_login_at', false],
    ['accounts', 'accounts.0.last_login_at', 'no zone', 'accounts.0.last_login_at', true],
    ['accounts', 'accounts.0.last_login_at', 'bad timestamp', 'accounts.0.last_login_at', true],
    ['accounts', 'accounts.0.roles_by_blog', 'null', 'accounts.0.roles_by_blog', false],
    ['accounts', 'accounts.0.roles_by_blog', 'true', 'accounts.0.roles_by_blog', true],
    ['accounts', 'accounts.0.is_super_admin', 'null', 'accounts.0.is_super_admin', false],
    ['accounts', 'accounts.0.is_super_admin', 'negative', 'accounts.0.is_super_admin', true],
    ['accounts', 'accounts.0.unfiltered_html_blogs', 'null', 'accounts.0.unfiltered_html_blogs', false],
    ['accounts', 'accounts.0.unfiltered_html_blogs', 'object', 'accounts.0.unfiltered_html_blogs', true],
    ['accounts', 'accounts.0.unfiltered_html_blogs.0', 'zero', 'accounts.0.unfiltered_html_blogs.0', true],
    ['accounts', 'accounts.0.app_passwords', 'null', 'accounts.0.app_passwords', false],
    ['accounts', 'accounts.0.app_passwords', 'true', 'accounts.0.app_passwords', true],
    ['accounts', 'accounts.0.app_passwords.count', 'null', 'accounts.0.app_passwords.count', false],
    ['accounts', 'accounts.0.app_passwords.count', 'false', 'accounts.0.app_passwords.count', true],
    ['accounts', 'accounts.0.app_passwords.count', 'negative', 'accounts.0.app_passwords.count', true],
    ['accounts', 'accounts.0.app_passwords.last_used_at', 'null', 'accounts.0.app_passwords.last_used_at', false],
    ['accounts', 'accounts.0.app_passwords.last_used_at', 'no zone', 'accounts.0.app_passwords.last_used_at', true],
    ['accounts', 'accounts.0.app_passwords.last_used_at', 'bad timestamp', 'accounts.0.app_passwords.last_used_at', true],
    ['health', 'schema', 'missing', 'schema', true],
    ['health', 'schema', 'zero', 'schema', true],
    ['health', 'sequence', 'missing', 'sequence', true],
    ['health', 'sequence', 'zero', 'sequence', true],
    ['health', 'sent_at', 'missing', 'sent_at', true],
    ['health', 'sent_at', 'no zone', 'sent_at', true],
    ['health', 'sent_at', 'bad timestamp', 'sent_at', true],
    ['health', 'agent_version', 'missing', 'agent_version', true],
    ['health', 'agent_version', 'true', 'agent_version', true],
    ['health', 'agent_version', 'long 33', 'agent_version', true],
    ['health', 'wp_version', 'null', 'wp_version', false],
    ['health', 'wp_version', 'true', 'wp_version', true],
    ['health', 'wp_version', 'long 33', 'wp_version', true],
    ['health', 'php_version', 'null', 'php_version', false],
    ['health', 'php_version', 'true', 'php_version', true],
    ['health', 'php_version', 'long 33', 'php_version', true],
    ['health', 'multisite', 'missing', 'multisite', true],
    ['health', 'multisite', 'negative', 'multisite', true],
    ['health', 'queue_depth', 'missing', 'queue_depth', true],
    ['health', 'queue_depth', 'false', 'queue_depth', true],
    ['health', 'queue_depth', 'negative', 'queue_depth', true],
    ['health', 'oldest_queued_at', 'null', 'oldest_queued_at', false],
    ['health', 'oldest_queued_at', 'no zone', 'oldest_queued_at', true],
    ['health', 'oldest_queued_at', 'bad timestamp', 'oldest_queued_at', true],
    ['health', 'last_ship_at', 'null', 'last_ship_at', false],
    ['health', 'last_ship_at', 'no zone', 'last_ship_at', true],
    ['health', 'last_ship_at', 'bad timestamp', 'last_ship_at', true],
    ['health', 'last_error', 'null', 'last_error', false],
    ['health', 'last_error', 'true', 'last_error', true],
    ['health', 'last_error', 'long 2001', 'last_error', true],
    ['health', 'blocklist_version', 'null', 'blocklist_version', false],
    ['health', 'blocklist_version', 'true', 'blocklist_version', true],
    ['health', 'blocklist_version', 'long 65', 'blocklist_version', true],
    ['health', 'disabled_classes', 'null', 'disabled_classes', false],
    ['health', 'disabled_classes', 'object', 'disabled_classes', true],
    ['health', 'disabled_classes', '21 items', 'disabled_classes', true],
    ['health', 'disabled_classes.0', 'repeated', 'disabled_classes.0', true],
    ['health', 'disabled_classes.0', 'float string', 'disabled_classes.0', true],
    ['health', 'sites', 'missing', 'sites', true],
    ['health', 'sites', 'object', 'sites', true],
    ['health', 'sites', 'too many', 'sites', true],
    ['health', 'sites.0.blog_id', 'missing', 'sites.0.blog_id', true],
    ['health', 'sites.0.blog_id', 'zero', 'sites.0.blog_id', true],
    ['health', 'sites.0.name', 'null', 'sites.0.name', false],
    ['health', 'sites.0.name', 'true', 'sites.0.name', true],
    ['health', 'sites.0.name', 'long 256', 'sites.0.name', true],
    ['health', 'sites.0.url', 'null', 'sites.0.url', false],
    ['health', 'sites.0.url', 'true', 'sites.0.url', true],
    ['health', 'sites.0.url', 'long 256', 'sites.0.url', true],
]);

it('checks the shape of roles by blog', function (string $stream, string $extras, mixed $rolesByBlog, bool $accepted): void {
    $rows = [['user_id' => 1], ['user_id' => 2, 'roles_by_blog' => $rolesByBlog]];

    expect(Rules::$extras([$stream => $rows]))->toBe($accepted ? [] : ["$stream.1.roles_by_blog" => 'shape']);
})->with([
    'sessions' => ['sessions', 'sessionExtras'],
    'accounts' => ['accounts', 'accountExtras'],
])->with([
    'absent as null' => [null, true],
    'one role' => [['1' => ['editor']], true],
    'two blogs' => [['1' => ['editor'], '7' => []], true],
    'a role of 64 bytes' => [['1' => [str_repeat('a', 64)]], true],
    'a role of 65 bytes' => [['1' => [str_repeat('a', 65)]], false],
    'a blog id that is not a number' => [['main' => ['editor']], false],
    'roles that are not a list' => [['1' => 'editor'], false],
    'a role that is not a string' => [['1' => [5]], false],
    'a bad role after a good one' => [['1' => ['editor', 5]], false],
    'a value that is not an object' => ['editor', false],
]);

it('limits the size of event meta to the byte', function (int $over, array $expected): void {
    $max = config('rollcall.ingest.max_meta_bytes');
    // {"n":"..."} is eight bytes around the string.
    $meta = ['n' => str_repeat('a', $max - 8 + $over)];

    expect(strlen(json_encode($meta)))->toBe($max + $over)
        ->and(Rules::eventExtras(['events' => [['meta' => $meta]]]))->toBe($expected);
})->with([
    'at the limit' => [0, []],
    'one byte over' => [1, ['events.0.meta' => 'size']],
]);
