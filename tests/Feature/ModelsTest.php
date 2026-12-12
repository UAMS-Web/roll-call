<?php

use App\Models\Account;
use App\Models\ActivitySample;
use App\Models\AlertNotification;
use App\Models\Batch;
use App\Models\BlockedAddress;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\HealthPing;
use App\Models\Heartbeat;
use App\Models\Identity;
use App\Models\IdentityEmailHash;
use App\Models\IdentityNote;
use App\Models\Install;
use App\Models\KnownNetwork;
use App\Models\Session;
use App\Models\Signal;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

it('keeps when a job last finished under its name', function (): void {
    $this->freezeTime();
    $beat = new Heartbeat;

    expect([$beat->getCasts(), $beat->getGuarded(), $beat->usesTimestamps(), $beat->getIncrementing()])->toBe([['ran_at' => 'datetime'], [], false, false])
        ->and(Heartbeat::last('a job'))->toBeNull();

    Heartbeat::beat('another job', now()->subDay());
    Heartbeat::beat('a job', now()->subHour());
    Heartbeat::beat('a job', now());

    expect(Heartbeat::last('a job')?->equalTo(now()))->toBeTrue()->and(Heartbeat::query()->count())->toBe(2);
});

it('casts, guards, and hides what each model says', function (string $model, array $casts, array $guarded, array $hidden, bool $timestamps): void {
    /** @var Model $instance */
    $instance = new $model;
    // The key's own cast is the framework's.
    $own = array_diff_key($instance->getCasts(), ['id' => true]);

    expect($own)->toBe($casts)
        ->and($instance->getGuarded())->toBe($guarded)
        ->and($instance->getHidden())->toBe($hidden)
        ->and($instance->usesTimestamps())->toBe($timestamps);
})->with([
    'account' => [Account::class, [
        'roles_by_blog' => 'array', 'is_super_admin' => 'boolean', 'first_seen_at' => 'datetime', 'last_login_at' => 'datetime',
        'last_seen_at' => 'datetime', 'deleted_in_wp_at' => 'datetime', 'registered_at' => 'datetime', 'app_password_last_used_at' => 'datetime',
        'unfiltered_html_blogs' => 'array', 'roster_seen_at' => 'datetime', 'identity_locked' => 'boolean', 'app_password_count' => 'integer', 'roles_as_of' => 'datetime', 'site_roles_as_of' => 'array',
        'super_admin_as_of' => 'datetime', 'user_login_as_of' => 'datetime', 'email_hash_as_of' => 'datetime',
    ], ['id'], [], true],
    'activity sample' => [ActivitySample::class, ['sampled_at' => 'datetime'], ['id'], [], false],
    'alert notification' => [AlertNotification::class, ['channels' => 'array', 'pending' => 'array', 'sent_at' => 'datetime'], ['id'], [], false],
    'batch' => [Batch::class, [
        'sequence' => 'integer', 'payload' => 'array', 'row_index' => 'array', 'event_count' => 'integer',
        'sent_at' => 'datetime', 'received_at' => 'datetime', 'processed_at' => 'datetime', 'requeued_at' => 'datetime',
    ], [], [], false],
    'blocked address' => [BlockedAddress::class, ['created_at' => 'datetime', 'expires_at' => 'datetime', 'removed_at' => 'datetime'], ['id'], [], true],
    'dashboard audit' => [DashboardAudit::class, ['detail' => 'array', 'occurred_at' => 'datetime'], ['id'], [], false],
    'event' => [Event::class, ['occurred_at' => 'datetime', 'received_at' => 'datetime', 'roles' => 'array', 'meta' => 'array'], ['id'], [], false],
    'health ping' => [HealthPing::class, ['received_at' => 'datetime'], ['id'], [], false],
    'identity' => [Identity::class, ['email' => 'encrypted', 'is_web_services' => 'boolean'], ['id'], ['email'], true],
    'identity email hash' => [IdentityEmailHash::class, [], ['id'], [], true],
    'identity note' => [IdentityNote::class, ['created_at' => 'datetime'], ['id'], [], true],
    'install' => [Install::class, [
        'key' => 'encrypted', 'key_rotated_at' => 'datetime', 'disabled_at' => 'datetime', 'is_demo' => 'boolean', 'is_multisite' => 'boolean',
        'last_ping_at' => 'datetime', 'oldest_queued_at' => 'datetime', 'last_ship_at' => 'datetime', 'last_roster_at' => 'datetime', 'disabled_classes' => 'array',
    ], ['id'], ['key'], true],
    'known network' => [KnownNetwork::class, [], ['id'], [], true],
    'session' => [Session::class, [
        'login_at' => 'datetime', 'expires_at' => 'datetime', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime',
        'last_census_at' => 'datetime', 'ended_at' => 'datetime',
    ], ['id'], [], true],
    'signal' => [Signal::class, [
        'context' => 'array', 'weight' => 'integer', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime',
        'acknowledged_at' => 'datetime', 'snoozed_until' => 'datetime', 'backfill' => 'boolean',
    ], ['id'], [], true],
    'site' => [Site::class, [], ['id'], [], true],
]);

it('fills, hides, and casts a user as declared', function (): void {
    $user = new User;

    expect($user->getFillable())->toBe(['name', 'email', 'password', 'role', 'totp_secret', 'totp_confirmed_at'])
        ->and($user->getHidden())->toBe(['password', 'remember_token', 'totp_secret'])
        ->and(array_diff_key($user->getCasts(), ['id' => true]))->toBe([
            'email_verified_at' => 'datetime', 'password' => 'hashed', 'totp_secret' => 'encrypted',
            'totp_confirmed_at' => 'datetime', 'last_login_at' => 'datetime', 'disabled_at' => 'datetime',
        ]);
});

it('shows a reviewer a raw address only for a dated, recent row', function (): void {
    $reviewer = User::factory()->role(User::REVIEWER)->make();

    expect($reviewer->canSeeRawIp(null))->toBeFalse()
        ->and($reviewer->canSeeRawIp(now()->subDay()))->toBeTrue();
});

it('reads roles by blog', function (): void {
    $account = new Account(['roles_by_blog' => ['3' => ['editor'], '5' => [], '07' => ['author', 'administrator']]]);

    expect($account->blogsWithRoles())->toBe([3, 7])
        ->and($account->isAdministratorAnywhere())->toBeTrue()
        ->and($account->rolesFor(3))->toBe(['editor'])
        ->and($account->rolesFor(4))->toBe([])
        ->and(new Account(['roles_by_blog' => ['3' => ['editor']]])->isAdministratorAnywhere())->toBeFalse()
        ->and((new Account)->isAdministratorAnywhere())->toBeFalse()
        ->and((new Account)->blogsWithRoles())->toBe([]);
});

it('keeps the roles of a later site even when an earlier one has nothing newer', function (): void {
    $account = new Account([
        'roles_by_blog' => ['1' => ['author'], '2' => ['administrator']],
        'site_roles_as_of' => ['1' => '2026-09-01T00:00:00Z', '2' => '2026-09-03T00:00:00Z'],
    ]);

    $changes = $account->snapshotOfRoles([1 => ['editor'], 2 => ['subscriber']], false, Carbon::parse('2026-09-02T00:00:00Z'));

    expect($changes['roles_by_blog'])->toBe([1 => ['editor'], 2 => ['administrator']]);
});

it('makes a batch id that is a lowercase ULID', function (): void {
    expect((new Batch)->newUniqueId())->toMatch('/^[0-9a-hjkmnp-tv-z]{26}$/');
});

it('counts a block as active until it is removed or expires', function (?string $removed, int $minutes, bool $active): void {
    $block = new BlockedAddress(['removed_at' => $removed, 'expires_at' => now()->addMinutes($minutes)]);

    expect($block->isActive())->toBe($active);
})->with([
    'in force' => [null, 5, true],
    'expired' => [null, -5, false],
    'removed' => ['2026-01-02 00:00:00', 5, false],
    'removed and expired' => ['2026-01-02 00:00:00', -5, false],
]);

it('records an audit row from the request, cut to the column widths', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $request = Request::create('/reports', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'b'.str_repeat('a', 599)]);
    $request->setUserResolver(fn (): User => $user);

    $row = DashboardAudit::record('export', str_repeat('t', 300), ['rows' => 1], request: $request)->refresh();

    expect([$row->user_id, $row->action, $row->target, $row->detail, $row->ip, $row->user_agent])
        ->toBe([$user->id, 'export', str_repeat('t', 255), ['rows' => 1], '203.0.113.9', 'b'.str_repeat('a', 511)])
        ->and($row->occurred_at->timestamp)->toBe(now()->timestamp);
});

it('records an audit row with nothing to say, from the current request', function (): void {
    $other = User::factory()->create();
    app()->instance('request', Request::create('/x', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.4', 'HTTP_USER_AGENT' => '']));

    $row = DashboardAudit::record('view', userId: $other->id)->refresh();

    expect([$row->user_id, $row->target, $row->detail, $row->ip, $row->user_agent])->toBe([$other->id, null, null, '198.51.100.4', null]);
});

it('labels an identity by name, or by number without one', function (): void {
    $named = Identity::create(['display_name' => 'Rae Marlowe']);
    $unnamed = Identity::create(['display_name' => null]);

    expect($named->label())->toBe('Rae Marlowe')
        ->and($unnamed->label())->toBe('Person #'.$unnamed->id);
});

it('scores an identity from its open, recent signals', function (): void {
    $identity = Identity::create(['display_name' => 'Rae Marlowe']);
    $signal = fn (int $weight, array $extra = []): Signal => Signal::create($extra + [
        'identity_id' => $identity->id, 'kind' => 'off_hours', 'weight' => $weight, 'fingerprint' => "score:$weight", 'evidence' => 'x',
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);

    expect($identity->score())->toBe(0);

    $signal(3);
    $signal(5, ['snoozed_until' => now()->subMinute()]);
    $signal(100, ['acknowledged_at' => now()]);
    $signal(1000, ['snoozed_until' => now()->addDay()]);
    $signal(10000, ['last_seen_at' => now()->subDays(config('rollcall.signals.score_days'))->subMinute()]);

    expect($identity->score())->toBe(8);
});

it('refuses to edit a note', function (): void {
    $identity = Identity::create(['display_name' => 'Rae Marlowe']);
    $note = IdentityNote::create(['identity_id' => $identity->id, 'user_id' => User::factory()->create()->id, 'body' => 'seen']);

    expect(fn () => $note->update(['body' => 'changed']))->toThrow(LogicException::class, 'Notes cannot be edited.');
});

it('registers an install with a key of its own and rotates it', function (): void {
    $this->freezeSecond();
    [$install, $key] = makeInstall();

    expect($install->public_id)->toMatch('/^[0-9a-hjkmnp-tv-z]{26}$/')
        // 32 random bytes in URL-safe base64 with no padding.
        ->and($key)->toMatch('/^'.$install->public_id.'\.[A-Za-z0-9_\-]{43}$/')
        ->and($install->key)->toBe($key)
        ->and($install->key_rotated_at->timestamp)->toBe(now()->timestamp);

    $this->travel(1)->hours();
    $next = $install->rotateKey();

    expect($next)->not->toBe($key)
        ->and($install->refresh()->key)->toBe($next)
        ->and($install->key_rotated_at->timestamp)->toBe(now()->timestamp);
});

it('writes keys with no character a URL would need to escape', function (): void {
    foreach (range(1, 50) as $ignored) {
        expect(Install::makeKey('id'))->toMatch('/^id\.[A-Za-z0-9_\-]{43}$/');
    }
});

it('leaves a disabled install out of the active ones', function (): void {
    [$active] = makeInstall();
    [$disabled] = makeInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    $disabled->forceFill(['disabled_at' => now()])->save();

    expect(Install::query()->active()->pluck('id')->all())->toBe([$active->id]);
});

it('keeps sessions seen within the window and not ended', function (): void {
    $query = Session::query()->activeWithin(15);
    $this->freezeSecond();

    expect($query->toSql())->toBe('select * from "sessions" where "ended_at" is null and "last_seen_at" >= ?')
        ->and(Carbon::parse(Session::query()->activeWithin(15)->getBindings()[0])->timestamp)->toBe(now()->subMinutes(15)->timestamp);
});

it('names every kind of signal', function (): void {
    expect(Signal::LABELS)->toBe([
        'concurrent_ips' => 'Sessions from different IPs at once',
        'concurrent_agents' => 'Sessions in different browsers at once',
        'impossible_travel' => 'Impossible travel',
        'new_network' => 'New kind of network',
        'off_hours' => 'Off-hours login',
        'dormant_reactivated' => 'Dormant account used again',
        'fail_then_success' => 'Failures, then success from a new IP',
        'ip_many_accounts' => 'One IP, many people',
        'app_password_new_ip' => 'Application password from a new IP',
        'address_known_elsewhere' => 'Address seen before only on other installs',
        'broad_admin' => 'Broad administrator access',
        'privilege_escalation' => 'Privilege escalation',
        'platform_change' => 'Platform change outside Web Services',
        'install_silent' => 'Install stopped reporting',
        'failed_login_burst' => 'Failed-login burst',
    ])
        ->and(new Signal(['kind' => 'off_hours'])->label())->toBe('Off-hours login')
        ->and(new Signal(['kind' => 'something_new'])->label())->toBe('something_new');
});

it('is open until acknowledged, or while a snooze has not run out', function (bool $acknowledged, ?int $snoozedFor, bool $open): void {
    $signal = new Signal([
        'acknowledged_at' => $acknowledged ? now() : null,
        'snoozed_until' => $snoozedFor === null ? null : now()->addMinutes($snoozedFor),
    ]);

    expect($signal->isOpen())->toBe($open);
})->with([
    'new' => [false, null, true],
    'snoozed' => [false, 5, false],
    'snooze over' => [false, -5, true],
    'acknowledged' => [true, null, false],
    'acknowledged, snooze over' => [true, -5, false],
]);

it('writes a signal as ticket text', function (): void {
    [$install] = makeInstall();
    $identity = Identity::create(['display_name' => 'Rae Marlowe']);
    $make = fn (array $about, string $print): Signal => Signal::create($about + [
        'kind' => 'off_hours', 'weight' => 3, 'fingerprint' => "ticket:$print", 'evidence' => 'Signed in at 2 a.m.',
        'first_seen_at' => '2026-01-02 08:00:00', 'last_seen_at' => '2026-01-02 18:30:00',
    ]);
    $person = $make(['identity_id' => $identity->id, 'install_id' => $install->id], 'a');
    $site = $make(['install_id' => $install->id], 'b');
    $estate = $make([], 'c');

    $text = fn (Signal $signal, string $who, string $link): string => "## Roll Call: Off-hours login\n\n"
        ."- **Who:** $who\n- **Weight:** 3\n- **First seen:** 2026-01-02 2:00 am Central\n- **Last seen:** 2026-01-02 12:30 pm Central\n"
        ."- **Signal ID:** {$signal->id}\n\n**Evidence:** Signed in at 2 a.m.\n\nLink: $link";

    expect($person->ticketMarkdown())->toBe($text($person, 'Rae Marlowe', route('person', $identity->id)))
        ->and($site->ticketMarkdown())->toBe($text($site, 'Example Clinic Network', route('alerts')))
        ->and($estate->ticketMarkdown())->toBe($text($estate, 'the estate', route('alerts')));
});

it('labels a site by name, then address, then blog number', function (): void {
    expect(new Site(['name' => 'Clinic', 'url' => 'https://clinic.example.org', 'blog_id' => 4])->label())->toBe('Clinic')
        ->and(new Site(['url' => 'https://clinic.example.org', 'blog_id' => 4])->label())->toBe('https://clinic.example.org')
        ->and(new Site(['blog_id' => 4])->label())->toBe('blog 4');
});

it('builds a usable install from its factory', function (): void {
    $this->freezeSecond();
    $install = Install::factory()->create()->refresh();

    expect($install->public_id)->toMatch('/^[0-9a-hjkmnp-tv-z]{26}$/')
        ->and($install->name)->toMatch('/^Example install [A-Za-z0-9]{4}$/')
        ->and($install->url)->toMatch('#^https://[a-z0-9]{8}\.example\.org$#')
        ->and($install->environment)->toBe('development')
        ->and($install->key)->toStartWith($install->public_id.'.')
        ->and($install->key_rotated_at->timestamp)->toBe(now()->timestamp);
});

it('builds a verified operator from the user factory, sharing one password hash', function (): void {
    $this->freezeSecond();
    $first = User::factory()->make();
    $second = User::factory()->make();

    expect($first->email_verified_at->timestamp)->toBe(now()->timestamp)
        ->and(Hash::check('password', $first->password))->toBeTrue()
        // Hashing once keeps the suite quick.
        ->and($second->password)->toBe($first->password)
        ->and($first->remember_token)->toHaveLength(10)
        ->and($first->role)->toBe(User::OPERATOR)
        ->and(User::factory()->unverified()->make()->email_verified_at)->toBeNull();
});
