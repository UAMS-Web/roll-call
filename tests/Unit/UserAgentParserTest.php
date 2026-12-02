<?php

use App\Services\UserAgentParser;

it('recognizes common browsers and tools', function (string $ua, ?string $family, ?string $os): void {
    expect((new UserAgentParser)->parse($ua))->toBe(['family' => $family, 'os' => $os]);
})->with([
    'chrome windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36', 'Chrome', 'Windows'],
    'edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36 Edg/129.0.0.0', 'Edge', 'Windows'],
    'safari mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Safari/605.1.15', 'Safari', 'macOS'],
    'firefox mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14.6; rv:130.0) Gecko/20100101 Firefox/130.0', 'Firefox', 'macOS'],
    'safari iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1', 'Safari', 'iOS'],
    'wp-cli' => ['WP CLI 2.12.0', 'WP-CLI', null],
    'wordpress' => ['WordPress/6.8.2; https://example.org', 'WordPress', null],
    'python' => ['python-requests/2.32.3', 'Python', null],
]);

it('returns nulls for an empty user agent', function (): void {
    expect((new UserAgentParser)->parse(''))->toBe(['family' => null, 'os' => null])
        ->and((new UserAgentParser)->parse(null))->toBe(['family' => null, 'os' => null]);
});
