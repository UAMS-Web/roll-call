<?php

use App\Http\Middleware\VerifyInstallSignature;
use App\Jobs\ComputeSignals;
use App\Mail\AlertMail;
use App\Mail\DigestMail;
use App\Models\Account;
use App\Models\AlertNotification;
use App\Models\BlockedAddress;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\IdentityEmailHash;
use App\Models\Install;
use App\Models\KnownNetwork;
use App\Models\Signal;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\AccountResolver;
use App\Services\AlertDispatcher;
use App\Services\Blocklist;
use App\Services\GeoIp;
use App\Services\IdentityMerger;
use App\Services\IpClassifier;
use App\Services\UserAgentParser;
use App\Support\MappedIpv4;
use GeoIp2\Database\Reader;
use GeoIp2\Model\Asn;
use GeoIp2\Model\City;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use MaxMind\Db\Reader\InvalidDatabaseException;
use Tests\Support\FakeGeoIp;

function emailHash(string $name): string
{
    return hash('sha256', $name.'@example.org');
}

function person(string $name, array $extra = []): Identity
{
    return Identity::create($extra + ['display_name' => $name]);
}

function finding(array $about): Signal
{
    return Signal::create($about + [
        'kind' => 'off_hours', 'weight' => 3, 'fingerprint' => uniqid('f', true), 'evidence' => 'Signed in at 2 a.m.',
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
}

it('reads the rest of the browsers and systems', function (string $ua, string $family, ?string $os): void {
    expect((new UserAgentParser)->parse($ua))->toBe(['family' => $family, 'os' => $os]);
})->with([
    'curl' => ['curl/8.4.0', 'curl', null],
    'opera' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/129.0 Safari/537.36 OPR/115.0', 'Opera', 'Linux'],
    'a crawler' => ['Examplebot/2.1 (+https://example.org/bot)', 'Bot', null],
    'android' => ['Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/129.0 Mobile Safari/537.36', 'Chrome', 'Android'],
    'chromeos' => ['Mozilla/5.0 (X11; CrOS x86_64 15633.69.0) AppleWebKit/537.36 Chrome/129.0 Safari/537.36', 'Chrome', 'ChromeOS'],
]);

it('treats a blank user agent as none', function (): void {
    expect((new UserAgentParser)->parse("  \t "))->toBe(['family' => null, 'os' => null]);
});

it('names the digest in its subject', function (): void {
    expect(new DigestMail(['title' => 'Weekly digest'])->envelope()->subject)->toBe('[Roll Call] Weekly digest');
});

it('limits ingest by install, or by address before one is known', function (): void {
    $limiter = RateLimiter::limiter('rollcall-ingest');
    $request = Request::create('/api/v1/events', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']);

    expect($limiter($request)->key)->toBe('ip:203.0.113.9');

    [$install] = makeInstall();
    $request->attributes->set(VerifyInstallSignature::INSTALL_ATTRIBUTE, $install);

    expect($limiter($request)->key)->toBe('install:'.$install->id)
        ->and($limiter($request)->maxAttempts)->toBe(config('rollcall.ingest.rate_per_minute'));
});

it('believes a forwarded address only from a listed proxy', function (): void {
    $ip = fn (): string => (new TrustProxies)->handle(
        Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50']),
        fn (Request $request): ResponseFactory|Response => response($request->ip()),
    )->getContent();

    expect($ip())->toBe('192.0.2.1');

    config(['rollcall.trusted_proxies' => ['192.0.2.1']]);
    new AppServiceProvider(app())->boot();
    $trusted = $ip();
    TrustProxies::flushState();

    expect($trusted)->toBe('203.0.113.50');
});

it('keeps the host of its own URLs whatever a listed proxy forwards as the prefix', function (string $prefix, string $path): void {
    // laravel/framework v13.46.0 (laravel/framework#62810): a prefix that is not a path is dropped, so it cannot move the host.
    config(['rollcall.trusted_proxies' => ['192.0.2.1']]);
    new AppServiceProvider(app())->boot();

    try {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/', ['X-Forwarded-Prefix' => $prefix]);
    } finally {
        TrustProxies::flushState();
    }

    $response->assertRedirect();
    // The host is the configured one (APP_URL), written out here rather than built by the generator under test.
    expect($response->headers->get('Location'))->toBe(rtrim((string) config('app.url'), '/').$path);
})->with([
    'a path' => ['/hub', '/hub/login'],
    'a path without its leading slash' => ['hub', '/hub/login'],
    'a scheme and a host' => ['https://evil.example', '/login'],
    'a host after two slashes' => ['//evil.example', '/login'],
    'a host after a backslash' => ['/\\evil.example', '/login'],
]);

it('ignores a forwarded prefix from a proxy that is not listed', function (): void {
    $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/', ['X-Forwarded-Prefix' => '/hub']);

    expect($response->headers->get('Location'))->toBe(rtrim((string) config('app.url'), '/').'/login');
});

it('gives each install and each WordPress user an account of its own, and remembers it', function (): void {
    // Ids chosen so that a cache key without its separator, or in another order, would collide.
    $one = Install::factory()->create(['id' => 1]);
    $eleven = Install::factory()->create(['id' => 11]);
    $resolver = new AccountResolver;
    $find = fn (Install $install, int $user): Account => $resolver->resolve($install, $user, null, null, now());

    // The last asks for a WordPress user number the first install already has.
    $accounts = [$find($one, 12), $find($eleven, 2), $find($one, 11), $find($eleven, 1), $find($eleven, 12)];

    expect(array_map(fn (Account $a): array => [$a->install_id, $a->wp_user_id], $accounts))->toBe([[1, 12], [11, 2], [1, 11], [11, 1], [11, 12]])
        ->and($find($one, 12))->toBe($accounts[0]);
});

it('keeps the login and hash it knows when a later sighting has none', function (): void {
    [$install] = makeInstall();
    $resolver = new AccountResolver;
    $account = $resolver->resolve($install, 5, 'rae', emailHash('rae'), now());
    $identity = $account->identity_id;

    foreach ([null, ''] as $login) {
        $account = $resolver->resolve($install, 5, $login, null, now());
    }

    expect([$account->fresh()->user_login, $account->fresh()->email_hash, $account->fresh()->identity_id])->toBe(['rae', emailHash('rae'), $identity]);
});

it('names a new person after the login, with or without an address', function (): void {
    [$install] = makeInstall();
    $resolver = new AccountResolver;

    expect($resolver->resolve($install, 1, 'rae', null, now())->identity->display_name)->toBe('rae')
        ->and($resolver->resolve($install, 2, 'bo', emailHash('bo'), now())->identity->display_name)->toBe('bo');
});

it('keeps an account with its person when its address changes, locked or not', function (): void {
    [$install] = makeInstall();
    $resolver = new AccountResolver;
    $free = $resolver->resolve($install, 1, 'rae', emailHash('rae'), now());
    $locked = $resolver->resolve($install, 2, 'bo', emailHash('bo'), now());
    $locked->forceFill(['identity_locked' => true])->save();
    [$freeWas, $lockedWas] = [$free->identity_id, $locked->identity_id];

    $free = $resolver->resolve($install, 1, 'rae', emailHash('rae.new'), now());
    $locked = $resolver->resolve($install, 2, 'bo', emailHash('bo.new'), now());

    expect([$free->identity_id, $locked->identity_id])->toBe([$freeWas, $lockedWas])
        ->and([$free->email_hash, $locked->email_hash])->toBe([emailHash('rae.new'), emailHash('bo.new')])
        // Neither person claims the new address.
        ->and(IdentityEmailHash::query()->count())->toBe(2);
});

it('finds a person again for a locked account that has lost one', function (): void {
    [$install] = makeInstall();
    $account = Account::create(['install_id' => $install->id, 'wp_user_id' => 3, 'identity_locked' => true, 'first_seen_at' => now()]);

    $account = (new AccountResolver)->resolve($install, 3, 'rae', emailHash('rae'), now());

    expect($account->identity->display_name)->toBe('rae');
});

it("uses the other worker's person when both link an address at once", function (): void {
    $winner = person('Rae Marlowe');
    // The other worker's row lands between the lookup and the insert.
    IdentityEmailHash::creating(function () use ($winner): void {
        DB::table('identity_email_hashes')->insert(['identity_id' => $winner->id, 'email_hash' => emailHash('rae'), 'created_at' => now(), 'updated_at' => now()]);

        throw new UniqueConstraintViolationException('pgsql', 'insert into identity_email_hashes', [], new Exception('duplicate key'));
    });

    expect((new AccountResolver)->identityFor(emailHash('rae'), 'rae')->id)->toBe($winner->id)
        ->and(Identity::query()->count())->toBe(1);
});

it('sends an alert at once for each urgent kind, and counts what it sent', function (string $kind): void {
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    $signal = finding(['kind' => $kind]);

    expect((new AlertDispatcher)->dispatch([$signal]))->toBe(1)
        ->and(AlertNotification::query()->sole()->dedupe_key)->toBe('signal:'.$signal->id)
        // The second run finds it already sent.
        ->and((new AlertDispatcher)->dispatch([$signal]))->toBe(0);

    Mail::assertSent(AlertMail::class, 1);
})->with(['impossible_travel', 'privilege_escalation', 'platform_change', 'install_silent', 'failed_login_burst']);

it('counts two alerts as two, and nothing as none', function (): void {
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    Mail::fake();

    expect((new AlertDispatcher)->dispatch([]))->toBe(0)
        ->and((new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent']), finding(['kind' => 'platform_change'])]))->toBe(2);
});

it('sends only what was seen in the last two hours', function (int $seconds, int $sent): void {
    $this->freezeSecond();
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org']]);

    expect((new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent', 'last_seen_at' => now()->subSeconds($seconds)])]))->toBe($sent);
})->with(['90 minutes' => [5400, 1], 'two hours' => [7200, 1], 'a second more' => [7201, 0], '150 minutes' => [9000, 0]]);

it('says who an urgent alert is about and where to look', function (): void {
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    [$install] = makeInstall();
    $rae = person('Rae Marlowe');

    (new AlertDispatcher)->dispatch([
        finding(['kind' => 'install_silent', 'identity_id' => $rae->id, 'install_id' => $install->id]),
        finding(['kind' => 'platform_change', 'install_id' => $install->id]),
        finding(['kind' => 'failed_login_burst']),
    ]);

    $sent = Mail::sent(AlertMail::class)->map(fn (AlertMail $m): array => [$m->subjectLine, $m->body, $m->url])->all();

    expect($sent)->toBe([
        ['[Roll Call] Install stopped reporting: Rae Marlowe', 'Signed in at 2 a.m.', route('person', $rae->id)],
        ['[Roll Call] Platform change outside Web Services: Example Clinic Network', 'Signed in at 2 a.m.', route('alerts')],
        ['[Roll Call] Failed-login burst: the estate', 'Signed in at 2 a.m.', route('alerts')],
    ]);
});

it('alerts once a day for each person whose score reaches the threshold', function (): void {
    $this->freezeSecond();
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org'], 'rollcall.signals.alert_score' => 8]);
    $created = [];
    $people = [];
    foreach (['low' => [7], 'high' => [5, 3], 'lower' => [1], 'higher' => [9]] as $name => $weights) {
        $people[$name] = person($name);
        foreach ($weights as $weight) {
            $created[] = finding(['identity_id' => $people[$name]->id, 'weight' => $weight, 'evidence' => "$name $weight"]);
        }
    }

    expect((new AlertDispatcher)->dispatch($created))->toBe(2)
        ->and((new AlertDispatcher)->dispatch($created))->toBe(0)
        ->and(AlertNotification::query()->orderBy('id')->pluck('dedupe_key')->sort()->values()->all())->toBe(collect([
            'score:'.$people['high']->id.':'.now()->toDateString(), 'score:'.$people['higher']->id.':'.now()->toDateString(),
        ])->sort()->values()->all());

    Mail::assertSent(AlertMail::class, fn (AlertMail $m): bool => $m->subjectLine === '[Roll Call] Score 8 for high'
        && $m->body === "Open signals in the last 7 days:\n- Off-hours login (weight 5): high 5\n- Off-hours login (weight 3): high 3"
        && $m->url === route('alerts'));
});

it('does not raise a score alert for inventory or old findings alone', function (): void {
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    $rae = person('Rae Marlowe');

    $created = [
        finding(['identity_id' => $rae->id, 'kind' => 'broad_admin', 'weight' => 9]),
        finding(['identity_id' => $rae->id, 'weight' => 9, 'last_seen_at' => now()->subHours(3)]),
    ];

    expect((new AlertDispatcher)->dispatch($created))->toBe(0);
});

it('posts to the Teams webhook with a time limit', function (): void {
    $posted = [];
    Http::fake(function ($request, array $options) use (&$posted) {
        $posted[] = [$request->url(), $request['text'], $options['timeout']];

        return Http::response('1');
    });
    config(['rollcall.alerts.emails' => [], 'rollcall.alerts.teams_webhook' => 'https://example.org/hook']);
    $signal = finding(['kind' => 'install_silent']);

    expect((new AlertDispatcher)->dispatch([$signal]))->toBe(1)
        ->and($posted)->toBe([['https://example.org/hook', "**Roll Call: Install stopped reporting: the estate**\n\nSigned in at 2 a.m.\n\n".route('alerts'), 10]])
        ->and(AlertNotification::query()->sole()->only(['kind', 'signal_id', 'subject', 'channels']))->toBe([
            'kind' => 'install_silent', 'signal_id' => $signal->id, 'subject' => 'Install stopped reporting: the estate', 'channels' => ['teams'],
        ]);
});

it('posts alert text to Teams as plain text, not as Markdown or HTML', function (): void {
    $posted = [];
    Http::fake(function ($request) use (&$posted) {
        $posted[] = $request['text'];

        return Http::response('1');
    });
    config(['rollcall.alerts.emails' => [], 'rollcall.alerts.teams_webhook' => 'https://example.org/hook']);

    (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent', 'evidence' => '[sign in](https://example.org/x) *now* _a_ `b` # c | d ~e~ <b>f</b> & g \\ h, 2 a.m. https://example.org/y WWW.example.org'])]);

    expect($posted)->toBe(["**Roll Call: Install stopped reporting: the estate**\n\n".'\\[sign in\\](https:'."\u{200B}".'//example.org/x) \\*now\\* \\_a\\_ \\`b\\` \\# c \\| d \\~e\\~ &lt;b&gt;f&lt;/b&gt; &amp; g \\\\ h, 2 a.m. https:'."\u{200B}".'//example.org/y WWW'."\u{200B}".'.example.org'."\n\n".route('alerts')]);
});

it('records an alert it had nowhere to send, and does not count it', function (): void {
    Mail::fake();
    Http::fake();
    config(['rollcall.alerts.emails' => null, 'rollcall.alerts.teams_webhook' => '']);

    expect((new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent'])]))->toBe(0)
        ->and(AlertNotification::query()->sole()->channels)->toBe([]);

    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('logs a channel that fails and tries the other', function (): void {
    Log::spy();
    Http::fake(['*' => Http::response('no', 500)]);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail is down'));
    config(['rollcall.alerts.emails' => ['ops@example.org'], 'rollcall.alerts.teams_webhook' => 'https://example.org/hook']);
    $signal = finding(['kind' => 'install_silent']);

    expect((new AlertDispatcher)->dispatch([$signal]))->toBe(0);

    Log::shouldHaveReceived('error')->with('Roll Call alert email failed', ['key' => 'signal:'.$signal->id, 'error' => RuntimeException::class])->once();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'Roll Call alert teams failed'
        && $context['key'] === 'signal:'.$signal->id && $context['error'] === RequestException::class)->once();
    expect(AlertNotification::query()->sole()->only(['channels', 'pending', 'attempts', 'body']))
        ->toBe(['channels' => [], 'pending' => ['email', 'teams'], 'attempts' => 1, 'body' => 'Signed in at 2 a.m.']);

    // Nothing to try adds no attempt.
    $alert = AlertNotification::query()->sole();
    $alert->forceFill(['attempts' => 0])->save();
    config(['rollcall.alerts.emails' => [], 'rollcall.alerts.teams_webhook' => '']);
    (new AlertDispatcher)->deliver();
    expect($alert->fresh()?->attempts)->toBe(0);
});

// ---- Alerts that could not be sent ----

/** Mail that fails while $down is true, and notes the body of what it sends. */
function flakyMail(bool &$down, array &$bodies): void
{
    $mailer = Mockery::mock();
    $mailer->shouldReceive('send')->andReturnUsing(function (AlertMail $m) use (&$down, &$bodies): void {
        if ($down) {
            throw new RuntimeException('mail is down');
        }

        $bodies[] = $m->body;
    });
    Mail::shouldReceive('to')->andReturn($mailer);
}

it('sends an alert late rather than never, and only by the channel that missed it', function (): void {
    $this->freezeSecond();
    $down = true;
    $bodies = [];
    flakyMail($down, $bodies);
    Http::fake(['*' => Http::response('1')]);
    config(['rollcall.alerts.emails' => ['ops@example.org'], 'rollcall.alerts.teams_webhook' => 'https://example.org/hook']);

    expect((new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent'])]))->toBe(1);
    $alert = AlertNotification::query()->sole();
    expect([$alert->channels, $alert->pending, $alert->attempts])->toBe([['teams'], ['email'], 1]);

    // Well past the two hours in which a finding is news.
    $this->travel(30)->hours();
    expect((new AlertDispatcher)->deliver())->toBe(0);
    $down = false;
    expect((new AlertDispatcher)->deliver())->toBe(1)
        ->and((new AlertDispatcher)->deliver())->toBe(0)
        ->and($bodies)->toBe(["This alert is late: an earlier try to send it failed.\n\nSigned in at 2 a.m."]);

    $alert->refresh();
    expect([$alert->channels, $alert->pending, $alert->attempts, $alert->body])->toBe([['teams', 'email'], [], 3, null])
        ->and($alert->sent_at->equalTo(now()))->toBeTrue();
    Http::assertSentCount(1);
});

it('keeps trying the second channel when the first has it, without restarting the week', function (): void {
    $this->freezeSecond();
    $posts = 0;
    Mail::fake();
    Http::fake(function () use (&$posts) {
        return Http::response('', ++$posts < 3 ? 500 : 200);
    });
    config(['rollcall.alerts.emails' => ['ops@example.org'], 'rollcall.alerts.teams_webhook' => 'https://example.org/hook']);
    (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent'])]);
    $raised = now();

    $this->travel(3)->days();
    expect((new AlertDispatcher)->deliver())->toBe(0)
        ->and(AlertNotification::query()->sole()->sent_at->equalTo($raised))->toBeTrue()
        ->and((new AlertDispatcher)->deliver())->toBe(1)
        ->and(AlertNotification::query()->sole()->channels)->toBe(['email', 'teams']);
    Mail::assertSent(AlertMail::class, 1);
});

it('tries a broken channel once a run, starting with the alert tried least', function (): void {
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    Log::spy();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail is down'));

    (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent']), finding(['kind' => 'platform_change'])]);
    Log::shouldHaveReceived('error')->once();
    expect(AlertNotification::query()->orderBy('id')->pluck('attempts')->all())->toBe([1, 0]);

    (new AlertDispatcher)->deliver();
    expect(AlertNotification::query()->orderBy('id')->pluck('attempts')->all())->toBe([1, 1])
        ->and(AlertNotification::query()->orderBy('id')->pluck('pending')->all())->toBe([['email'], ['email']]);
});

it('gives up on an alert after a week', function (int $seconds, int $sent): void {
    $this->freezeSecond();
    $down = true;
    $bodies = [];
    flakyMail($down, $bodies);
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent'])]);

    $down = false;
    $this->travel($seconds)->seconds();

    expect((new AlertDispatcher)->deliver())->toBe($sent)
        ->and($bodies)->toBe($sent === 0 ? [] : ["This alert is late: an earlier try to send it failed.\n\nSigned in at 2 a.m."]);
})->with(['a week' => [604800, 1], 'a second more' => [604801, 0]]);

it('keeps an alert for a channel that is not set up just now, and sends it once it is', function (): void {
    Mail::fake();
    AlertNotification::create(['dedupe_key' => 'k', 'kind' => 'install_silent', 'subject' => 'x', 'body' => 'Signed in at 2 a.m.', 'channels' => [], 'pending' => ['email'], 'attempts' => 1, 'sent_at' => now()]);
    config(['rollcall.alerts.emails' => []]);
    (new AlertDispatcher)->deliver();
    Mail::assertNothingSent();

    expect(AlertNotification::query()->sole()->only(['channels', 'pending', 'attempts', 'body']))->toBe(['channels' => [], 'pending' => ['email'], 'attempts' => 1, 'body' => 'Signed in at 2 a.m.']);

    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    expect((new AlertDispatcher)->deliver())->toBe(1)
        ->and(AlertNotification::query()->sole()->only(['channels', 'pending', 'body']))->toBe(['channels' => ['email'], 'pending' => [], 'body' => null]);
});

it('logs a failed channel by the class of its error, never its message', function (): void {
    config(['rollcall.alerts.emails' => [], 'rollcall.alerts.teams_webhook' => 'https://example.webhook.office.com/secret-path']);
    Http::fake(fn () => throw new RuntimeException('cURL error 6 for https://example.webhook.office.com/secret-path'));
    Log::spy();

    (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent'])]);

    Log::shouldHaveReceived('error')->once()->with('Roll Call alert teams failed', Mockery::on(fn (array $c): bool => $c['error'] === RuntimeException::class));
});

it('logs a warning about the hub once, with what it says', function (): void {
    Log::spy();

    (new AlertDispatcher)->warn('k', 'Something is wrong', 'In detail.');
    Log::shouldHaveReceived('warning')->once()->with('Roll Call: Something is wrong', ['detail' => 'In detail.']);

    (new AlertDispatcher)->warn('k', 'Something is wrong', 'In detail.');
    Log::shouldHaveReceived('warning')->once();
});

it('does not send while another run is sending', function (): void {
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org'], 'database.connections.other' => config('database.connections.pgsql')]);
    $other = DB::connection('other');
    $other->select('select pg_advisory_lock(hashtext(?))', [AlertDispatcher::LOCK]);

    $while = (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent'])]);
    $other->select('select pg_advisory_unlock(hashtext(?))', [AlertDispatcher::LOCK]);
    (new AlertDispatcher)->deliver();

    // The lock is given back, so the next run in another process is not shut out.
    $free = data_get($other->selectOne('select pg_try_advisory_lock(hashtext(?)) as locked', [AlertDispatcher::LOCK]), 'locked');
    $other->disconnect();

    expect($while)->toBe(0)->and($free)->toBeTrue();
    Mail::assertSent(AlertMail::class, 1);
});

it('never sends what it was told to leave', function (): void {
    Mail::fake();
    config(['rollcall.alerts.emails' => ['ops@example.org']]);
    $this->freezeTime();
    $signals = [finding(['kind' => 'off_hours']), finding(['kind' => 'install_silent']), finding(['kind' => 'platform_change'])];

    (new AlertDispatcher)->suppress($signals);

    expect((new AlertDispatcher)->missed(now()->subHour()))->toBe([])
        ->and((new AlertDispatcher)->dispatch($signals))->toBe(0)
        ->and(AlertNotification::query()->count())->toBe(2);
    Mail::assertNothingSent();
});

it('finds each urgent finding that has no alert', function (): void {
    $this->travelTo(Carbon::parse('2026-12-11 18:00:00.700', 'UTC'));
    [$sent, $one, $two] = [finding(['kind' => 'install_silent']), finding(['kind' => 'platform_change']), finding(['kind' => 'impossible_travel'])];
    AlertNotification::create(['dedupe_key' => 'x', 'kind' => 'x', 'signal_id' => $sent->id, 'subject' => 'x', 'channels' => [], 'pending' => [], 'sent_at' => now()]);
    $edge = finding(['kind' => 'install_silent', 'last_seen_at' => now()->subDays(7)]);
    finding(['kind' => 'install_silent', 'last_seen_at' => now()->subDays(7)->subSecond()]);
    finding(['kind' => 'install_silent', 'backfill' => true]);

    expect(array_map(fn (Signal $s): int => $s->id, (new AlertDispatcher)->missed(now())))->toBe([$one->id, $two->id, $edge->id]);
});

it('cuts a long subject to the column', function (): void {
    Mail::fake();
    $name = str_repeat('n', 255);
    $rae = person($name);

    (new AlertDispatcher)->dispatch([finding(['kind' => 'install_silent', 'identity_id' => $rae->id])]);

    expect(AlertNotification::query()->sole()->subject)->toBe(mb_substr('Install stopped reporting: '.$name, 0, 255));
});

it('explains each entry it refuses', function (string $cidr, ?string $message): void {
    KnownNetwork::create(['cidr' => '203.0.113.128/25', 'label' => 'Example campus', 'ip_class' => 'uams']);

    expect((new Blocklist)->refusal($cidr))->toBe($message);
})->with(function (): array {
    $form = 'Enter one address like 203.0.113.7, or a range like 203.0.113.0/24.';
    $private = 'Private, loopback, and link-local addresses cannot be blocked.';
    $v4 = 'IPv4 ranges can be no wider than /24.';
    $v6 = 'IPv6 ranges can be no wider than /64.';
    $campus = 'That address is in the known network "Example campus" (uams). Blocking it could lock out a whole office.';

    return [
        'surrounding space' => [' 198.51.100.7 ', null],
        'not an address' => ['999.1.1.1', $form],
        'ipv4 /32' => ['198.51.100.7/32', null],
        'ipv4 /33' => ['198.51.100.7/33', $v4],
        'ipv4 /25' => ['198.51.100.0/25', null],
        'ipv4 /23' => ['198.51.100.0/23', $v4],
        'ipv6 single' => ['2001:db8::1', null],
        'ipv6 /128' => ['2001:db8::1/128', null],
        'ipv6 /129' => ['2001:db8::1/129', $v6],
        'ipv6 /64' => ['2001:db8:1:2::/64', null],
        'ipv6 /65' => ['2001:db8:1:2::/65', null],
        'ipv6 /63' => ['2001:db8:1:2::/63', $v6],
        'loopback v6' => ['::1', $private],
        'link-local v4' => ['169.254.1.1', $private],
        'link-local v6' => ['fe80::1', $private],
        'this network' => ['0.0.0.1', $private],
        'unspecified v6' => ['::', $private],
        'inside a campus' => ['203.0.113.200', $campus],
        'a range around a campus' => ['203.0.113.0/24', $campus],
    ];
});

it("protects VA and Children's networks too", function (string $class): void {
    KnownNetwork::create(['cidr' => '203.0.113.0/24', 'label' => 'Example site', 'ip_class' => $class]);

    expect((new Blocklist)->refusal('203.0.113.7'))->toBe("That address is in the known network \"Example site\" ($class). Blocking it could lock out a whole office.");
})->with(['va', 'ach']);

it('blocks for one, seven, or thirty days, and seven for anything else', function (int $asked, int $days): void {
    $this->freezeSecond();
    $entry = (new Blocklist)->add('198.51.100.7', $asked, 'Guessing', User::factory()->create());

    expect($entry->expires_at->timestamp)->toBe(now()->addDays($days)->timestamp);
})->with([[1, 1], [7, 7], [30, 30], [0, 7], [2, 7], [6, 7], [8, 7], [29, 7], [31, 7], [99, 7]]);

it('records who added and removed a block', function (): void {
    $this->freezeSecond();
    [$install] = makeInstall();
    $operator = User::factory()->create();
    $entry = (new Blocklist)->add(' 198.51.100.7 ', 7, '  Guessing  ', $operator, $install->id);

    expect($entry->only(['cidr', 'install_id', 'reason', 'created_by']))->toBe(['cidr' => '198.51.100.7', 'install_id' => $install->id, 'reason' => 'Guessing', 'created_by' => $operator->id])
        ->and($entry->created_at->timestamp)->toBe(now()->timestamp);

    (new Blocklist)->remove($entry, $operator);

    expect($entry->fresh()->removed_by)->toBe($operator->id)
        ->and($entry->fresh()->removed_at->timestamp)->toBe(now()->timestamp)
        ->and(DashboardAudit::query()->orderBy('id')->get()->map(fn (DashboardAudit $a): array => [$a->action, $a->target, $a->detail])->all())->toEqual([
            ['block_add', 'blocked:'.$entry->id, ['cidr' => '198.51.100.7', 'days' => 7, 'install' => $install->id]],
            ['block_remove', 'blocked:'.$entry->id, ['cidr' => '198.51.100.7']],
        ]);
});

it('gives a reason when none is written, and cuts a long one', function (string $given, string $stored): void {
    expect((new Blocklist)->add('198.51.100.7', 7, $given, User::factory()->create())->reason)->toBe($stored);
})->with([
    'blank' => ['   ', 'Added from the dashboard'],
    'long' => ['b'.str_repeat('a', 1200), 'b'.str_repeat('a', 999)],
]);

it('sends an install its own and the shared blocks, with a version of them', function (): void {
    $this->freezeSecond();
    [$install] = makeInstall();
    [$other] = makeInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    $add = fn (string $cidr, ?int $id) => BlockedAddress::create(['cidr' => $cidr, 'install_id' => $id, 'reason' => 'x', 'created_at' => now(), 'expires_at' => now()->addDay()]);
    $add('198.51.100.1', null);
    $add('198.51.100.2', $other->id);
    $add('198.51.100.3', $install->id);
    $expires = now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z');
    $entries = [['cidr' => '198.51.100.1', 'expires_at' => $expires], ['cidr' => '198.51.100.3', 'expires_at' => $expires]];

    expect((new Blocklist)->forInstall($install))->toBe(['version' => hash('sha256', json_encode($entries)), 'entries' => $entries]);
});

it('sends no more than a thousand blocks', function (): void {
    [$install] = makeInstall();
    BlockedAddress::query()->insert(array_map(fn (int $n): array => ['cidr' => '198.51.100.7', 'reason' => 'x', 'created_at' => now(), 'expires_at' => now()->addDay()], range(1, 1001)));

    expect((new Blocklist)->forInstall($install)['entries'])->toHaveCount(1000);
});

it('looks nothing up for an address that is not public', function (?string $ip): void {
    $geo = readingGeoIp(Mockery::mock(Reader::class), Mockery::mock(Reader::class));

    expect($geo->lookup($ip))->toBe(['country' => null, 'region' => null, 'city' => null, 'lat' => null, 'lon' => null, 'asn' => null, 'asn_org' => null]);
})->with([null, 'nonsense', '10.0.0.1', '127.0.0.1']);

/** A GeoIp already opened on the given readers. */
function readingGeoIp(?Reader $city, ?Reader $asn): GeoIp
{
    $geo = new GeoIp;
    foreach (['city' => $city, 'asn' => $asn, 'opened' => true] as $property => $value) {
        new ReflectionProperty(GeoIp::class, $property)->setValue($geo, $value);
    }

    return $geo;
}

it('reads the place and network owner of a public address', function (): void {
    $city = Mockery::mock(Reader::class);
    $city->shouldReceive('city')->andReturn(new City([
        'country' => ['iso_code' => 'US'], 'subdivisions' => [['iso_code' => 'AR']], 'city' => ['names' => ['en' => 'Little Rock']],
        'location' => ['latitude' => 34.7, 'longitude' => -92.3], 'traits' => ['ip_address' => '203.0.113.7', 'prefix_len' => 24],
    ], ['en']));
    $asn = Mockery::mock(Reader::class);
    $asn->shouldReceive('asn')->andReturn(new Asn(['autonomous_system_number' => 64500, 'autonomous_system_organization' => 'Example Net', 'ip_address' => '203.0.113.7', 'prefix_len' => 24]));

    expect(readingGeoIp($city, $asn)->lookup('203.0.113.7'))->toBe([
        'country' => 'US', 'region' => 'AR', 'city' => 'Little Rock', 'lat' => 34.7, 'lon' => -92.3, 'asn' => 64500, 'asn_org' => 'Example Net',
    ])
        ->and(readingGeoIp($city, null)->available())->toBeTrue()
        ->and(readingGeoIp(null, $asn)->available())->toBeTrue()
        ->and(readingGeoIp(null, null)->available())->toBeFalse();
});

/** A GeoIp pointed at a directory holding the given files, each of which is not a database. */
function brokenGeoDirectory(string ...$editions): string
{
    $dir = sys_get_temp_dir().'/rc-geo-broken-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    foreach ($editions as $edition) {
        file_put_contents("$dir/$edition.mmdb", 'not a database');
    }

    config(['rollcall.geoip.path' => $dir]);

    return $dir;
}

it('opens whichever database is there, so a broken one is an error', function (string $edition): void {
    brokenGeoDirectory($edition);

    expect(fn (): array => (new GeoIp)->lookup('203.0.113.7'))->toThrow(InvalidDatabaseException::class)
        ->and(fn (): bool => (new GeoIp)->available())->toThrow(InvalidDatabaseException::class);
})->with(['GeoLite2-City', 'GeoLite2-ASN']);

it('looks for its databases once, until it is reset', function (): void {
    $dir = brokenGeoDirectory();
    $geo = new GeoIp;

    expect($geo->available())->toBeFalse();

    file_put_contents("$dir/GeoLite2-City.mmdb", 'not a database');

    expect($geo->available())->toBeFalse();

    $geo->reset();

    expect(fn (): bool => $geo->available())->toThrow(InvalidDatabaseException::class);
});

it('merges a person, their web services mark and name included, and audits it', function (bool $fromMarked, ?string $intoName, ?string $name): void {
    [$install] = makeInstall();
    $operator = User::factory()->create();
    $into = Identity::create(['display_name' => $intoName]);
    $from = person('Rae Marlowe', ['is_web_services' => $fromMarked]);
    $account = Account::create(['install_id' => $install->id, 'wp_user_id' => 1, 'identity_id' => $from->id, 'first_seen_at' => now()]);

    $merged = (new IdentityMerger)->merge($into, $from, $operator);

    expect($merged->is_web_services)->toBe($fromMarked)
        ->and($merged->display_name)->toBe($name)
        ->and([$account->fresh()->identity_id, $account->fresh()->identity_locked])->toBe([$into->id, true]);

    $audit = DashboardAudit::query()->sole();

    expect([$audit->action, $audit->target, $audit->user_id])->toBe(['identity_merge', 'identity:'.$into->id, $operator->id])
        ->and($audit->detail)->toEqual(['merged_identity' => $from->id, 'merged_name' => 'Rae Marlowe', 'accounts' => [$account->id]]);
})->with([
    'a marked person into an unnamed one' => [true, null, 'Rae Marlowe'],
    'an unmarked person into a named one' => [false, 'R. Marlowe', 'R. Marlowe'],
]);

it('keeps the mark the surviving person already had', function (): void {
    $into = person('Rae', ['is_web_services' => true]);

    expect((new IdentityMerger)->merge($into, person('Bo'), User::factory()->create())->is_web_services)->toBeTrue();
});

it('splits an account into a person of its own, taking an address nobody else there uses', function (?string $displayName, string $named, bool $shared): void {
    [$install] = makeInstall();
    $operator = User::factory()->create();
    $old = person('Rae Marlowe');
    $make = fn (int $user, string $hash): Account => Account::create([
        'install_id' => $install->id, 'wp_user_id' => $user, 'identity_id' => $old->id, 'user_login' => "user$user",
        'display_name' => $displayName, 'email_hash' => $hash, 'linked_email_hash' => $hash, 'first_seen_at' => now(),
    ]);
    $account = $make(1, emailHash('rae'));
    $make(2, $shared ? emailHash('rae') : emailHash('bo'));
    IdentityEmailHash::create(['identity_id' => $old->id, 'email_hash' => emailHash('rae')]);

    $new = (new IdentityMerger)->split($account, $operator);

    expect($new->display_name)->toBe($named)
        ->and([$account->fresh()->identity_id, $account->fresh()->identity_locked])->toBe([$new->id, true])
        ->and(IdentityEmailHash::query()->where('email_hash', emailHash('rae'))->value('identity_id'))->toBe($shared ? $old->id : $new->id);

    $audit = DashboardAudit::query()->sole();

    expect([$audit->action, $audit->target, $audit->user_id])->toBe(['identity_split', 'identity:'.$old->id, $operator->id])
        ->and($audit->detail)->toEqual(['account' => $account->id, 'new_identity' => $new->id]);
})->with([
    'a display name, an address of its own' => ['Rae M', 'Rae M', false],
    'no display name, a shared address' => [null, 'user1', true],
]);

it('splits an account with no address', function (): void {
    [$install] = makeInstall();
    $old = person('Rae Marlowe');
    $make = fn (int $user): Account => Account::create(['install_id' => $install->id, 'wp_user_id' => $user, 'identity_id' => $old->id, 'user_login' => "user$user", 'first_seen_at' => now()]);
    $account = $make(1);
    $make(2);

    expect((new IdentityMerger)->split($account, User::factory()->create())->display_name)->toBe('user1');
});

it('classes nothing it cannot read as unknown, whatever the lookup says', function (?string $ip): void {
    $owner = ['asn_org' => 'Example Cloud'];
    $classifier = new IpClassifier(new FakeGeoIp(['' => $owner, 'nonsense' => $owner, '203.0.113.7' => $owner]));

    expect($classifier->classify($ip))->toBe('unknown')
        ->and($classifier->classify('203.0.113.7'))->toBe('hosting');
})->with([null, '', 'nonsense']);

it('guesses nothing without an owner or a pattern list', function (): void {
    $classifier = new IpClassifier(new FakeGeoIp);

    expect($classifier->guessFromOwner(null))->toBe('unknown')
        ->and($classifier->guessFromOwner(''))->toBe('unknown')
        ->and($classifier->guessFromOwner('Comcast Cable'))->toBe('residential');

    config(['rollcall.asn_residential_patterns' => null, 'rollcall.asn_hosting_patterns' => null]);

    expect($classifier->guessFromOwner('Comcast Cable'))->toBe('unknown');
});

it('describes an address, cutting what is too long for its column', function (): void {
    $classifier = new IpClassifier(new FakeGeoIp(['203.0.113.7' => [
        'region' => 'ABCDEFGHIJ', 'city' => 'b'.str_repeat('a', 129), 'lat' => 34.7, 'lon' => -92.3, 'asn_org' => 'z'.str_repeat('a', 169),
    ]]));

    expect($classifier->describe('203.0.113.7'))->toBe([
        'ip_class' => 'unknown', 'ip_hash' => $classifier->hash('203.0.113.7'), 'geo_country' => 'US', 'geo_region' => 'ABCDEFGH',
        'geo_city' => 'b'.str_repeat('a', 119), 'geo_lat' => 34.7, 'geo_lon' => -92.3, 'asn' => 64500, 'asn_org' => 'z'.str_repeat('a', 159),
    ])
        ->and($classifier->describe('198.51.100.1'))->toBe([
            'ip_class' => 'unknown', 'ip_hash' => $classifier->hash('198.51.100.1'), 'geo_country' => null, 'geo_region' => null,
            'geo_city' => null, 'geo_lat' => null, 'geo_lon' => null, 'asn' => null, 'asn_org' => null,
        ]);
});

it('hashes an address without regard to case, and no address not at all', function (): void {
    $classifier = new IpClassifier(new FakeGeoIp);

    expect($classifier->hash('2001:DB8::A'))->toBe($classifier->hash('2001:db8::a'))
        ->and($classifier->hash(null))->toBeNull()
        ->and($classifier->hash(''))->toBeNull();
});

it('needs an IP salt of 32 characters', function (): void {
    config(['rollcall.ip_hash_salt' => str_repeat('s', 31)]);

    expect(fn (): string => IpClassifier::salt())->toThrow(RuntimeException::class);

    config(['rollcall.ip_hash_salt' => str_repeat('s', 32)]);

    expect(IpClassifier::salt())->toBe(str_repeat('s', 32));
});

it('reads the known networks once, and keeps them cached for five minutes', function (): void {
    $this->freezeSecond();
    Cache::forget(IpClassifier::CACHE_KEY);
    $classify = fn (IpClassifier $c): string => $c->classify('203.0.113.7');
    $first = new IpClassifier(new FakeGeoIp);

    expect($classify($first))->toBe('unknown');

    KnownNetwork::create(['cidr' => '203.0.113.0/24', 'label' => 'Example campus', 'ip_class' => 'uams']);
    $this->travel(299)->seconds();

    expect($classify(new IpClassifier(new FakeGeoIp)))->toBe('unknown');

    $this->travel(1)->seconds();

    expect($classify(new IpClassifier(new FakeGeoIp)))->toBe('uams')
        // The first one still holds what it read, until told to forget.
        ->and($classify($first))->toBe('unknown');

    $first->forget();

    expect($classify($first))->toBe('uams');
});

it('reads no owner as unknown, even beside an empty pattern', function (?string $owner): void {
    config(['rollcall.asn_residential_patterns' => ['']]);

    expect(new IpClassifier(new FakeGeoIp)->guessFromOwner($owner))->toBe('unknown');
})->with([null, '']);

it('compares a known network and an address as the addresses they name', function (string $network, string $cidr, bool $refused): void {
    KnownNetwork::create(['cidr' => $network, 'label' => 'Example campus', 'ip_class' => 'uams']);

    $message = (new Blocklist)->refusal($cidr);

    expect($message === null)->toBe(! $refused)
        ->and($message ?? '')->toContain($refused ? 'known network "Example campus"' : '');
})->with([
    'a mapped network, the plain address' => ['::ffff:203.0.113.7/128', '203.0.113.7', true],
    'a mapped network with no length' => ['::ffff:203.0.113.7', '203.0.113.7', true],
    'a mapped network in hexadecimal' => ['::ffff:cb00:7107/128', '203.0.113.7', true],
    'a mapped range, an address inside' => ['::ffff:203.0.113.0/120', '203.0.113.200', true],
    'a mapped range, a range around it' => ['::ffff:203.0.113.128/121', '203.0.113.0/24', true],
    'a mapped range, an address outside' => ['::ffff:203.0.113.0/121', '203.0.113.200', false],
    'a plain network, the mapped address' => ['203.0.113.7/32', '::ffff:203.0.113.7', true],
    'a plain network, a mapped range' => ['203.0.113.0/25', '::ffff:203.0.113.0/120', true],
    'a plain network, another mapped address' => ['203.0.113.7/32', '::ffff:203.0.113.8', false],
    'a plain network, a mapped range around it' => ['203.0.113.128/25', '::ffff:203.0.113.0/120', true],
    'a plain network, the plain address' => ['203.0.113.7/32', '203.0.113.7', true],
    'a plain network, another address' => ['203.0.113.7/32', '203.0.113.8', false],
    'an IPv6 network, an address inside' => ['2001:db8:1:2::/64', '2001:db8:1:2::7', true],
    'an IPv6 network, an address outside' => ['2001:db8:1:2::/64', '2001:db8:1:3::7', false],
]);

it('classifies against a mapped known network as against the IPv4 one it names', function (string $network, string $ip, string $class): void {
    KnownNetwork::create(['cidr' => $network, 'label' => 'Example campus', 'ip_class' => 'uams']);

    expect(new IpClassifier(new FakeGeoIp)->classify($ip))->toBe($class);
})->with([
    'a plain address inside' => ['::ffff:203.0.113.0/120', '203.0.113.7', 'uams'],
    'a plain address, a network in hexadecimal' => ['::ffff:cb00:7107', '203.0.113.7', 'uams'],
    'a mapped address inside' => ['::ffff:203.0.113.0/120', '::ffff:203.0.113.7', 'uams'],
    'a plain address outside' => ['::ffff:203.0.113.0/121', '203.0.113.200', 'unknown'],
    'a plain IPv4 network' => ['203.0.113.0/24', '203.0.113.7', 'uams'],
    'an IPv6 network' => ['2001:db8::/32', '2001:db8::7', 'uams'],
    'an IPv6 network, an IPv4 address' => ['2001:db8::/32', '203.0.113.7', 'unknown'],
]);

it('lets a narrower network win over a wider one written in mapped form', function (): void {
    KnownNetwork::create(['cidr' => '::ffff:203.0.113.0/120', 'label' => 'Wide', 'ip_class' => 'hosting']);
    KnownNetwork::create(['cidr' => '203.0.113.107/32', 'label' => 'Narrow', 'ip_class' => 'uams']);

    expect(new IpClassifier(new FakeGeoIp)->classify('203.0.113.107'))->toBe('uams')
        ->and(new IpClassifier(new FakeGeoIp)->classify('203.0.113.8'))->toBe('hosting');
});

it('holds a mapped entry to the rules for the IPv4 address it names', function (string $cidr, ?string $message): void {
    $refusal = (new Blocklist)->refusal($cidr);

    $message === null ? expect($refusal)->toBeNull() : expect($refusal)->toStartWith($message);
})->with([
    'one address' => ['::ffff:203.0.113.7', null],
    'a /24' => ['::ffff:203.0.113.0/120', null],
    'wider than /24' => ['::ffff:203.0.113.0/119', 'IPv4 ranges can be no wider than /24.'],
    'a length that is wide for IPv4 and narrow for IPv6' => ['::ffff:203.0.113.7/96', 'IPv4 ranges can be no wider than /24.'],
    'a length short of the mapping itself' => ['::ffff:203.0.113.7/64', 'IPv4 ranges can be no wider than /24.'],
    'longer than an address' => ['::ffff:203.0.113.7/129', 'IPv6 ranges can be no wider than /64.'],
    'private' => ['::ffff:10.1.2.3', 'Private, loopback, and link-local addresses cannot be blocked.'],
    'loopback' => ['::ffff:127.0.0.1', 'Private, loopback, and link-local addresses cannot be blocked.'],
]);

it('refuses an IPv6 range that takes in a reserved address', function (string $cidr): void {
    expect((new Blocklist)->refusal($cidr))->toBe('Private, loopback, and link-local addresses cannot be blocked.');
})->with(['::2/64', '::1:0:0/64', '0:0:0:0:1::/64']);

it('rewrites a mapped range from its ninety-sixth bit on', function (string $range, string $becomes): void {
    expect(MappedIpv4::range($range))->toBe($becomes);
})->with([
    'a bit short of the mapping' => ['::ffff:203.0.113.7/95', '::ffff:203.0.113.7/95'],
    'the mapping alone' => ['::ffff:203.0.113.7/96', '203.0.113.7/0'],
    'a bit past it' => ['::ffff:203.0.113.7/97', '203.0.113.7/1'],
]);

it('stores a mapped entry as the IPv4 one it names', function (string $typed, string $stored): void {
    $user = User::factory()->create();

    expect((new Blocklist)->add($typed, 1, 'Password guessing', $user)->cidr)->toBe($stored);
})->with([
    'dotted' => [' ::ffff:203.0.113.7 ', '203.0.113.7'],
    'hexadecimal' => ['::ffff:cb00:7107', '203.0.113.7'],
    'a range' => ['0:0:0:0:0:ffff:cb00:7100/120', '203.0.113.0/24'],
    'a plain address' => ['203.0.113.7', '203.0.113.7'],
    'a plain range' => ['203.0.113.0/24', '203.0.113.0/24'],
    'an IPv6 range' => ['2001:db8:1:2::/64', '2001:db8:1:2::/64'],
    'a mapped length too short to be IPv4' => ['::ffff:203.0.113.7/64', '::ffff:203.0.113.7/64'],
]);

it('logs a database error by its statement and SQL state, without the values', function (): void {
    Log::spy();
    $pdo = new PDOException('SQLSTATE[23514]: Check violation: Failing row contains (198.51.100.7, rae@example.org)');
    new ReflectionProperty(Exception::class, 'code')->setValue($pdo, '23514');

    report(new QueryException('pgsql', 'insert into events (ip, user_login) values (?, ?)', ['198.51.100.7', 'rae@example.org'], $pdo));

    Log::shouldHaveReceived('error')->once()->with('Database error (SQLSTATE 23514)', ['connection' => 'pgsql', 'sql' => 'insert into events (ip, user_login) values (?, ?)']);
    Log::shouldNotHaveReceived('error', [Mockery::on(fn (mixed $m): bool => str_contains((string) json_encode($m), '198.51.100.7')), Mockery::any()]);
});

it('takes a job back no sooner than the longest job may run', function (): void {
    expect(config('queue.connections.redis.retry_after'))->toBe(660)->toBeGreaterThan((new ComputeSignals)->timeout);
});
