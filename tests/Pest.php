<?php

use App\Models\Install;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// A signal rule that throws is reported and the run goes on, so a broken rule would otherwise pass unseen.
pest()->beforeEach(fn () => Exceptions::fake()->throwOnReport())->in('Feature/Signals/SignalEngineTest.php', 'Feature/Signals/SignalRulesTest.php');

/*
| Test fixtures use invented people, example.org addresses, and documentation IP ranges only
| (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24).
*/

/**
 * @return array{0: Install, 1: string}
 */
function makeInstall(array $attributes = []): array
{
    return Install::register($attributes + [
        'name' => 'Example Clinic Network',
        'url' => 'https://clinic.example.org',
        'environment' => 'development',
    ]);
}

function envelope(int $sequence, array $extra = []): array
{
    return [
        'schema' => 1,
        'sequence' => $sequence,
        'sent_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'agent_version' => '0.1.0',
    ] + $extra;
}

function sampleEvent(array $overrides = []): array
{
    return array_replace([
        'event_id' => (string) Str::uuid(),
        'blog_id' => 1,
        'event' => 'login.success',
        'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'user_id' => 12,
        'user_login' => 'rmarlowe',
        'user_email_hash' => hash_hmac('sha256', 'rmarlowe@example.org', 'test-email-salt-0123456789abcdef0123'),
        'roles' => ['editor'],
        'ip' => '198.51.100.7',
        'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15',
        'request_id' => 'a1b2c3d4e5f60718',
        'actor_id' => null,
        'object_type' => null,
        'object_id' => null,
        'object_label' => null,
        'meta' => [],
    ], $overrides);
}

function sampleSession(array $overrides = []): array
{
    return array_replace([
        'user_id' => 12,
        'user_login' => 'rmarlowe',
        'user_email_hash' => hash_hmac('sha256', 'rmarlowe@example.org', 'test-email-salt-0123456789abcdef0123'),
        'roles_by_blog' => ['1' => ['editor']],
        'is_super_admin' => false,
        'token_hash' => hash('sha256', Str::random(20)),
        'login_at' => now()->subHour()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'expires_at' => now()->addDays(2)->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'ip' => '198.51.100.7',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Safari/537.36',
        'last_seen_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z'),
    ], $overrides);
}

/**
 * Post a body to an ingest endpoint signed the way the agent signs: HMAC-SHA256 over the exact bytes sent.
 */
function signedPost(string $uri, Install $install, string $key, array|string $body, bool $gzip = false, array $headers = []): TestResponse
{
    $raw = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES);
    if ($gzip) {
        $raw = gzencode($raw);
    }

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ROLLCALL_INSTALL' => $install->public_id,
        'HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.hash_hmac('sha256', $raw, $key),
        'HTTP_USER_AGENT' => 'uamswp-roll-call/0.1.0',
    ];
    if ($gzip) {
        $server['HTTP_CONTENT_ENCODING'] = 'gzip';
    }

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', $uri, [], [], [], $server, $raw);
}
