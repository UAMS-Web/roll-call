<?php

use App\Jobs\ApplyRetention;
use App\Jobs\IngestBatch;
use App\Livewire\BlocklistPage;
use App\Livewire\Reports;
use App\Mail\AlertMail;
use App\Models\Account;
use App\Models\Batch;
use App\Models\BlockedAddress;
use App\Models\Event;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

afterEach(fn () => Cache::flush());

it('expires a half-finished sign-in after five minutes', function (): void {
    User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);
    $this->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse'])->assertRedirect('/login/totp');

    $this->travel(6)->minutes();
    $user = User::first();
    $this->post('/login/totp', ['code' => (new Google2FA)->getCurrentOtp($user->totp_secret)])->assertRedirect('/login');
    $this->assertGuest();
});

it('caps authenticator guesses per person across addresses', function (): void {
    User::factory()->create(['email' => 'nhale@example.org', 'password' => 'correct horse']);

    $statuses = [];
    foreach (range(1, 11) as $i) {
        $ip = '203.0.113.'.$i;
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => 'nhale@example.org', 'password' => 'correct horse']);
        $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login/totp', ['code' => '000000'])->status();
    }

    expect(array_slice($statuses, 0, 10))->not->toContain(429)->and($statuses[10])->toBe(429);
});

it('ends a dashboard sign-in after 12 hours even when active', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/')->assertOk();

    $this->travel(13)->hours();
    $this->get('/')->assertRedirect('/login');
});

it('shows reviewers a hash instead of block list addresses older than 30 days', function (): void {
    BlockedAddress::create(['cidr' => '203.0.113.77', 'reason' => 'old', 'created_at' => now()->subDays(45), 'expires_at' => now()->subDays(15), 'removed_at' => now()->subDays(40)]);

    $this->actingAs(User::factory()->role(User::REVIEWER)->create());
    Livewire::test(BlocklistPage::class)->set('show', 'removed')->assertDontSee('203.0.113.77')->assertSee('hash ');

    $this->actingAs(User::factory()->create());
    Livewire::test(BlocklistPage::class)->set('show', 'removed')->assertSee('203.0.113.77');
});

it('refuses ingest without real salts', function (): void {
    config(['rollcall.ip_hash_salt' => 'short']);
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent()]]))->assertStatus(503)->assertExactJson(['status' => 'error']);
    expect(Batch::count())->toBe(0);
});

it('stores an event whose text holds control characters, and every other event in its batch', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['event' => 'login.failed', 'user_agent' => "Mozilla/5.0\u{0001}", 'meta' => ['username' => "jdoe\u{0000}"]]),
        sampleEvent(['object_label' => "Title\u{0000}hidden"]),
        sampleEvent(['object_label' => 'Plain']),
    ]]))->assertStatus(202)->assertJson(['accepted' => 3]);

    $events = Event::query()->orderBy('batch_position')->get();

    expect($events)->toHaveCount(3)
        ->and($events[0]->user_agent)->toBe("Mozilla/5.0\u{FFFD}")
        ->and($events[0]->meta['username'])->toBe("jdoe\u{FFFD}")
        ->and($events->pluck('object_label')->slice(1)->values()->all())->toBe(["Title\u{FFFD}hidden", 'Plain']);
    $this->artisan('rollcall:verify-integrity')->assertSuccessful();
});

it('rejects impossible times and huge sequence jumps', function (): void {
    [$install, $key] = makeInstall();

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['occurred_at' => '2026-02-30T25:00:00.000000Z'])]]))
        ->assertStatus(422)->assertJson(['fields' => ['events.0.occurred_at']]);

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => []]))->assertStatus(202);
    signedPost('/api/v1/events', $install, $key, envelope(5000000, ['events' => []]))->assertStatus(422)->assertJson(['fields' => ['sequence']]);
    signedPost('/api/v1/events', $install, $key, envelope(2, ['events' => []]))->assertStatus(202);
});

it('measures meta size the way the agent does, so non-Latin text is not rejected', function (): void {
    [$install, $key] = makeInstall();
    $names = array_fill(0, 20, str_repeat('Уведомление', 7));

    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(['event' => 'gf.notification_changed', 'meta' => ['count' => 20, 'active' => 20, 'names' => $names]])]]))
        ->assertStatus(202);
});

it('strips forbidden keys at any depth and masks email addresses', function (): void {
    [$install, $key] = makeInstall();

    $response = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent([
        'user_login' => 'jane.doe@example.org',
        'object_label' => 'Contact jane.doe@example.org today',
        'meta' => ['outer' => ['password' => 'x', 'keep' => 'ok', 'note' => 'from sam@example.org']],
    ])]]))->assertStatus(202);

    $e = Event::firstOrFail();
    expect($e->user_login)->toBe('j***@example.org')
        ->and($e->object_label)->toBe('Contact j***@example.org today')
        ->and($e->meta)->toBe(['outer' => ['keep' => 'ok', 'note' => 'from s***@example.org']])
        ->and(Batch::find($response->json('batch_id'))->stripped_meta_keys)->toBe(4)
        ->and(Account::firstOrFail()->user_login)->toBe('j***@example.org');
});

it('clears failed batch payloads after 30 days and keeps no SQL in the error', function (): void {
    [$install] = makeInstall();
    $batch = Batch::create(['install_id' => $install->id, 'stream' => 'events', 'sequence' => 1, 'body_hash' => str_repeat('a', 64), 'signature' => str_repeat('b', 64),
        'received_at' => now()->subDays(31), 'payload' => ['events' => []], 'status' => 'pending']);
    new IngestBatch($batch->id)->failed(new QueryException('pgsql', 'insert into events values (?)', ['198.51.100.7'], new Exception('boom')));

    expect($batch->fresh()->error)->not->toContain('198.51.100.7')->not->toContain('insert into');

    (new ApplyRetention)->handle();
    expect($batch->fresh()->payload)->toBeNull();
});

it('never lets one install rename a person with accounts elsewhere', function (): void {
    [$a, $keyA] = makeInstall();
    [$b, $keyB] = makeInstall(['name' => 'Example Research Portal', 'url' => 'https://research.example.org']);
    signedPost('/api/v1/events', $a, $keyA, envelope(1, ['events' => [sampleEvent(['user_id' => 5])]]))->assertStatus(202);
    $identity = Identity::firstOrFail();
    $identity->forceFill(['display_name' => 'rmarlowe'])->save();

    signedPost('/api/v1/accounts', $b, $keyB, envelope(1, [
        'roster' => ['id' => (string) Str::uuid(), 'taken_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'page' => 1, 'pages' => 1],
        'accounts' => [['user_id' => 9, 'user_login' => 'rmarlowe', 'display_name' => 'Attacker Chosen Name', 'user_email_hash' => Account::first()->email_hash,
            'registered_at' => null, 'last_login_at' => null, 'roles_by_blog' => [], 'is_super_admin' => false, 'unfiltered_html_blogs' => [], 'app_passwords' => ['count' => 0, 'last_used_at' => null]]],
    ]))->assertStatus(202);

    expect($identity->fresh()->display_name)->toBe('rmarlowe');
});

it('does not turn display names into links in alert emails, and sandboxes the digest preview', function (): void {
    $html = new AlertMail('[Roll Call] test', 'Login by [Verify your session](https://evil.example)', 'https://roll-call.test/alerts')->render();
    expect($html)->not->toContain('href="https://evil.example"');

    $this->actingAs(User::factory()->create());
    Livewire::test(Reports::class)->set('tab', 'daily')->assertSeeHtml('sandbox=""');
});
