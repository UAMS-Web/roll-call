<?php

use App\Models\HealthPing;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function healthBody(int $sequence, array $extra = []): array
{
    return envelope($sequence, $extra + [
        'wp_version' => '6.8.2',
        'php_version' => '8.2.12',
        'multisite' => true,
        'queue_depth' => 14,
        'oldest_queued_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'last_ship_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'last_error' => null,
        'sites' => [
            ['blog_id' => 1, 'name' => 'Example Main', 'url' => 'https://clinic.example.org/'],
            ['blog_id' => 2, 'name' => 'Example Nursing', 'url' => 'https://clinic.example.org/nursing/'],
        ],
    ]);
}

it('records the ping, updates the install, and upserts sites', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/health', $install, $key, healthBody(1))
        ->assertStatus(202)
        ->assertJson(['status' => 'accepted', 'config' => ['email_salt' => 'test-email-salt-0123456789abcdef0123']]);

    $install->refresh();
    expect($install->last_ping_at)->not->toBeNull()
        ->and($install->queue_depth)->toBe(14)
        ->and($install->is_multisite)->toBeTrue()
        ->and($install->wp_version)->toBe('6.8.2')
        ->and(abs((float) $install->clock_skew_seconds))->toBeLessThan(5)
        ->and(Site::where('install_id', $install->id)->count())->toBe(2)
        ->and(HealthPing::first()->batch_id)->toBe($response->json('batch_id'));
});

it('measures clock skew from sent_at', function (): void {
    [$install, $key] = makeInstall();
    $body = healthBody(1);
    $body['sent_at'] = now()->subSeconds(90)->utc()->format('Y-m-d\TH:i:s.u\Z');

    signedPost('/api/v1/health', $install, $key, $body)->assertStatus(202);

    expect((float) $install->fresh()->clock_skew_seconds)->toBeGreaterThan(85)->toBeLessThan(95);
});

it('turns an install silent after 15 minutes without a ping', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/health', $install, $key, healthBody(1))->assertStatus(202);

    expect($install->fresh()->isSilent())->toBeFalse();

    $this->travel(16)->minutes();
    expect($install->fresh()->isSilent())->toBeTrue();
});

it('stores the switched-off event classes and replaces them on every ping', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/health', $install, $key, healthBody(1))->assertStatus(202);
    expect($install->fresh()->disabled_classes)->toBeNull();

    // Stored in a fixed order whatever order the agent sends.
    signedPost('/api/v1/health', $install, $key, healthBody(2, ['disabled_classes' => ['platform', 'content']]))->assertStatus(202);
    expect($install->fresh()->disabled_classes)->toBe(['content', 'platform']);

    $site = Site::where('install_id', $install->id)->where('blog_id', 1)->firstOrFail();
    $this->actingAs(User::factory()->role(User::AUDITOR)->create());
    $this->get('/health')->assertOk()->assertSee('Event classes off: content, platform');
    $this->get('/sites/'.$site->id)->assertOk()->assertSee('Event classes off: content, platform');

    signedPost('/api/v1/health', $install, $key, healthBody(3, ['disabled_classes' => []]))->assertStatus(202);
    expect($install->fresh()->disabled_classes)->toBe([]);
    $this->get('/health')->assertOk()->assertDontSee('Event classes off');
    $this->get('/sites/'.$site->id)->assertOk()->assertDontSee('Event classes off');

    // An older agent that omits the field: stored as not reported.
    signedPost('/api/v1/health', $install, $key, healthBody(4))->assertStatus(202);
    expect($install->fresh()->disabled_classes)->toBeNull();
});

it('refuses disabled classes outside the switchable three', function (mixed $classes): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/health', $install, $key, healthBody(1, ['disabled_classes' => $classes]))
        ->assertStatus(422)
        ->assertJsonPath('status', 'invalid');

    expect($install->fresh()->last_ping_at)->toBeNull();
})->with([
    'authentication' => [['authentication']],
    'identity' => [['content', 'identity']],
    'unknown name' => [['everything']],
    'not a list' => [['content' => true]],
    'a string' => ['content'],
    'a repeat' => [['content', 'content']],
    'too many' => [['content', 'platform', 'integration', 'content']],
    'a number' => [[1]],
]);

it('drops a site address that is not a web address, and still takes the ping', function (string $address): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/health', $install, $key, healthBody(1, ['sites' => [
        ['blog_id' => 1, 'name' => 'Example Main', 'url' => $address],
        ['blog_id' => 2, 'name' => 'Example Nursing', 'url' => 'https://clinic.example.org/nursing/'],
    ]]))->assertStatus(202);

    expect($install->fresh()->last_ping_at)->not->toBeNull()
        ->and(DB::table('sites')->where('install_id', $install->id)->orderBy('blog_id')->pluck('url')->all())
        ->toBe([null, 'https://clinic.example.org/nursing/']);
})->with([
    'script' => 'javascript:alert(1)',
    'script in mixed case' => 'JaVaScRiPt:alert(1)',
    'script split by a tab' => "java\tscript:alert(1)",
    'script with a web address after it' => 'javascript:alert(1)//https://clinic.example.org/',
    'script with a web address on the next line' => "javascript:alert(1)\nhttps://clinic.example.org/",
    'web scheme without a host' => 'https:alert(1)',
    'data' => 'data:text/html,<script>alert(1)</script>',
    'vbscript' => 'vbscript:msgbox(1)',
    'another scheme that starts like one' => 'httpx://clinic.example.org/',
    'relative' => '/',
    'no scheme' => '//clinic.example.org/',
]);

it('keeps a site address that is a web address', function (string $address): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/health', $install, $key, healthBody(1, ['sites' => [
        ['blog_id' => 1, 'name' => 'Example Main', 'url' => $address],
    ]]))->assertStatus(202);

    expect(DB::table('sites')->where('install_id', $install->id)->value('url'))->toBe($address);
})->with([
    'https' => 'https://clinic.example.org/',
    'http' => 'http://clinic.example.org/',
    'upper case' => 'HTTPS://CLINIC.EXAMPLE.ORG/',
    'port and path' => 'http://localhost:8080/pharmacy/',
    'not ASCII' => 'https://clínica.example.org/',
]);

it('accepts a site with no address', function (?string $address): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/health', $install, $key, healthBody(1, ['sites' => [
        ['blog_id' => 1, 'name' => 'Example Main', 'url' => $address],
    ]]))->assertStatus(202);

    expect(Site::sole()->url)->toBeNull();
})->with(['null' => null, 'blank' => '']);
