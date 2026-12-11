<?php

use App\Http\Middleware\ThrottleInstall;
use App\Http\Middleware\VerifyInstallSignature;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/** An unsigned request to the events endpoint from one address, naming whatever install it likes. */
function unsignedFrom(string $ip, string $installId): void
{
    test()->call('POST', '/api/v1/events', server: ['REMOTE_ADDR' => $ip, 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ROLLCALL_INSTALL' => $installId, 'HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.str_repeat('0', 64)], content: '{}')
        ->assertUnauthorized();
}

it("checks the signature before it spends an install's allowance", function (): void {
    $middleware = Route::getRoutes()->getByName('api.events')?->gatherMiddleware() ?? [];
    $sorted = app('router')->resolveMiddleware($middleware);
    $position = fn (string $class): int|false => array_search($class, $sorted, true);

    expect($position(VerifyInstallSignature::class))->toBeLessThan($position(ThrottleInstall::class));
});

it('does not let unsigned requests from an address use up the allowance of an agent there', function (): void {
    config(['rollcall.ingest.rate_per_minute' => 3]);
    [$install, $key] = makeInstall();

    foreach (range(1, 5) as $n) {
        unsignedFrom('203.0.113.9', $install->public_id);
    }

    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(202);
});

it('limits each install to its allowance of signed requests', function (): void {
    config(['rollcall.ingest.rate_per_minute' => 2]);
    [$install, $key] = makeInstall();

    $statuses = array_map(fn (int $n): int => signedPost('/api/v1/events', $install, $key, envelope($n, ['events' => [sampleEvent()]]))->status(), [1, 2, 3]);

    expect($statuses)->toBe([202, 202, 429]);
});

it('gives each install ID its own bucket before the signature, and caps the address across all of them', function (): void {
    config(['rollcall.ingest.address_rate_per_minute' => 6000]);
    $limiter = RateLimiter::limiter('rollcall-ingest-ip');
    $limits = fn (?string $header): array => array_map(fn (Limit $l): array => [$l->key, $l->maxAttempts], $limiter(Request::create('/api/v1/events', 'POST', server: array_filter(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_ROLLCALL_INSTALL' => $header]))));

    expect([$limits('01aaaaaaaaaaaaaaaaaaaaaaaa'), $limits('not an id'), $limits(null)])->toBe([
        [['ip:203.0.113.9|01aaaaaaaaaaaaaaaaaaaaaaaa', 600], ['address:203.0.113.9', 6000]],
        [['ip:203.0.113.9|-', 600], ['address:203.0.113.9', 6000]],
        [['ip:203.0.113.9|-', 600], ['address:203.0.113.9', 6000]],
    ]);
});

it('refuses unsigned requests past the address cap however they vary the install they name, and says when to retry', function (): void {
    config(['rollcall.ingest.address_rate_per_minute' => 3]);
    foreach (['01aaaaaaaaaaaaaaaaaaaaaaaa', '01bbbbbbbbbbbbbbbbbbbbbbbb', '01cccccccccccccccccccccccc'] as $id) {
        unsignedFrom('203.0.113.9', $id);
    }

    test()->call('POST', '/api/v1/events', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ROLLCALL_INSTALL' => '01dddddddddddddddddddddddd'], content: '{}')
        ->assertStatus(429)->assertExactJson(['status' => 'rate_limited'])->assertHeader('Retry-After');
    unsignedFrom('198.51.100.7', '01dddddddddddddddddddddddd');
});

it('answers an unsigned request the same whether the install it names exists or not', function (): void {
    [$install] = makeInstall();
    $probe = fn (string $id): array => (function () use ($id): array {
        $response = test()->call('POST', '/api/v1/events', server: ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ROLLCALL_INSTALL' => $id], content: '{}');

        return [$response->status(), $response->headers->get('X-RateLimit-Remaining')];
    })();

    $probe('01aaaaaaaaaaaaaaaaaaaaaaaa');
    $unknown = $probe('01bbbbbbbbbbbbbbbbbbbbbbbb');
    $known = $probe($install->public_id);

    expect($known)->toBe($unknown)->and($known[0])->toBe(401);
});
