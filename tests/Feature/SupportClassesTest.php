<?php

use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\Signal;
use App\Models\User;
use App\Support\AccountLists;
use App\Support\Digest;
use App\Support\Display;
use App\Support\ExportSigner;
use App\Support\Scope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function supportAccount(int $installId, int $userId, array $attributes = []): Account
{
    return Account::forceCreate($attributes + [
        'install_id' => $installId, 'wp_user_id' => $userId, 'user_login' => sprintf('user%02d', $userId), 'first_seen_at' => now(),
    ]);
}

function supportSignal(string $kind, int $number, Carbon $at, array $about = []): Signal
{
    return Signal::create($about + [
        'kind' => $kind, 'weight' => 3, 'fingerprint' => "support:$kind:$number", 'evidence' => "number $number",
        'first_seen_at' => $at, 'last_seen_at' => $at,
    ]);
}

/**
 * Store events directly, one batch for all of them.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function supportEvents(array $rows): void
{
    [$install] = makeInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    $install->forceFill(['last_ping_at' => now(), 'disabled_at' => now()])->save();
    $site = $install->site(1);
    $batch = $install->batches()->create([
        'stream' => 'events', 'sequence' => 1, 'body_hash' => str_repeat('b', 64), 'signature' => str_repeat('c', 64),
        'item_count' => count($rows), 'received_at' => now(), 'status' => 'processed',
    ]);

    foreach ($rows as $position => $row) {
        DB::table('events')->insert($row + [
            'event_uuid' => sprintf('5d1c2b3a-4f5e-4a6b-8c7d-%012d', $position), 'install_id' => $install->id, 'site_id' => $site->id,
            'batch_id' => $batch->id, 'event' => 'login.success', 'event_class' => 'authentication',
            'occurred_at' => now()->subHour(), 'received_at' => now(), 'row_hash' => str_repeat('d', 64),
        ]);
    }
}

it('builds the daily digest with its limits and its window', function (): void {
    $this->freezeSecond();
    [$install] = makeInstall();
    $install->forceFill(['last_ping_at' => now()])->save();
    [$quiet] = makeInstall(['name' => 'Quiet', 'url' => 'https://quiet.example.org']);
    [$broken] = makeInstall(['name' => 'Broken', 'url' => 'https://broken.example.org']);
    $broken->forceFill(['last_ping_at' => now(), 'last_error' => 'cannot ship'])->save();

    foreach (range(1, 51) as $n) {
        supportSignal('off_hours', $n, now()->subHour(), ['install_id' => $install->id]);
    }

    foreach ([[1, 120], [2, 121], [3, 119], [4, 122]] as [$userId, $days]) {
        supportAccount($install->id, $userId, ['last_login_at' => now()->subDays($days)]);
    }

    supportEvents(array_map(fn (int $n): array => [
        'event' => 'login.failed', 'ip_hash' => str_pad((string) $n, 64, '0', STR_PAD_LEFT), 'meta' => json_encode(['username' => 'a']),
    ], range(1, 11)));

    $daily = Digest::build('daily');

    expect($daily['type'])->toBe('daily')
        ->and($daily['title'])->toBe('Roll Call daily digest')
        ->and($daily['period'])->toBe('the last 24 hours')
        ->and($daily['signals'])->toHaveCount(50)
        ->and($daily['signals'][0]->relationLoaded('identity'))->toBeTrue()
        ->and($daily['signals'][0]->relationLoaded('install'))->toBeTrue()
        ->and($daily['failedSources'])->toHaveCount(10)
        ->and($daily['newlyStale']->pluck('user_login')->all())->toBe(['user01', 'user02'])
        ->and($daily['newlyStale'][0]->relationLoaded('install'))->toBeTrue()
        ->and($daily['installProblems']->pluck('id')->sort()->values()->all())->toBe([$quiet->id, $broken->id])
        ->and($daily['installProblems']->keys()->all())->toBe([0, 1]);
});

it('builds the weekly digest with its limits and its window', function (): void {
    $this->freezeSecond();
    [$install] = makeInstall();
    $roleEvents = ['user.role_changed', 'user.added_to_site', 'user.removed_from_site', 'superadmin.granted', 'superadmin.revoked', 'user.created', 'user.deleted'];
    $logins = array_map(fn (int $n): array => ['account_id' => supportAccount($install->id, $n)->id], range(1, 11));
    $changes = array_map(fn (int $n): array => ['event' => $roleEvents[$n % 7], 'event_class' => 'identity', 'occurred_at' => now()->subMinutes($n)], range(0, 30));

    supportEvents([...$logins, ...$changes]);
    foreach (range(1, 21) as $n) {
        supportSignal($n % 2 === 0 ? 'concurrent_ips' : 'concurrent_agents', $n, now()->subDays(7));
    }

    // Heavier than the rest, so it would lead the list if the window let it in.
    supportSignal('concurrent_ips', 22, now()->subDays(7)->subSecond(), ['weight' => 9]);
    foreach ([7 * 86400, 7 * 86400 + 1] as $ago) {
        DashboardAudit::create(['action' => 'export', 'occurred_at' => now()->subSeconds($ago)]);
    }

    $weekly = Digest::build('weekly');

    expect($weekly['type'])->toBe('weekly')
        ->and($weekly['title'])->toBe('Roll Call weekly digest')
        ->and($weekly['period'])->toBe('the last 7 days')
        ->and($weekly['mostLogins'])->toHaveCount(10)
        ->and($weekly['sharing'])->toHaveCount(20)
        ->and($weekly['sharing']->pluck('weight')->unique()->all())->toBe([3])
        ->and($weekly['sharing'][0]->relationLoaded('identity'))->toBeTrue()
        ->and($weekly['roleChanges'])->toHaveCount(30)
        ->and($weekly['roleChanges']->pluck('event')->unique()->sort()->values()->all())->toBe(collect($roleEvents)->sort()->values()->all())
        ->and($weekly['roleChanges'][0]->relationLoaded('install'))->toBeTrue()
        ->and($weekly['exports'])->toBe(1);
});

it('formats a time in the display zone and says when there is none', function (): void {
    $at = Carbon::parse('2026-01-02 18:05:00', 'UTC');
    $this->travelTo($at->copy()->addHours(3));

    expect(Display::time($at))->toBe('Jan 2, 12:05 pm')
        ->and(Display::time($at, 'H:i'))->toBe('12:05')
        ->and(Display::time(null))->toBe('-')
        ->and($at->format('H:i'))->toBe('18:05')
        ->and(Display::ago($at))->toBe('3h ago')
        ->and(Display::ago(null))->toBe('never');
});

it('shows a raw address only to someone allowed to see it', function (?string $role, ?string $ip, ?string $hash, ?int $daysAgo, string $shown): void {
    $viewer = $role === null ? null : User::factory()->role($role)->make();

    expect(Display::ip($viewer, $ip, $hash, $daysAgo === null ? null : now()->subDays($daysAgo)->toImmutable()))->toBe($shown);
})->with([
    'no address, a hash' => ['operator', null, 'abcdefghijklmnop', 1, 'hash abcdefghij'],
    'an empty address, a hash' => ['operator', '', 'abcdefghijklmnop', 1, 'hash abcdefghij'],
    'neither' => ['operator', null, null, 1, '-'],
    'no address, an empty hash' => ['operator', '', '', 1, '-'],
    'an operator' => ['operator', '203.0.113.5', 'abcdefghijklmnop', 90, '203.0.113.5'],
    'a reviewer, recent' => ['reviewer', '203.0.113.5', 'abcdefghijklmnop', 1, '203.0.113.5'],
    'a reviewer, old' => ['reviewer', '203.0.113.5', 'abcdefghijklmnop', 90, 'hash abcdefghij'],
    'a reviewer, undated' => ['reviewer', '203.0.113.5', 'abcdefghijklmnop', null, 'hash abcdefghij'],
    'nobody' => [null, '203.0.113.5', 'abcdefghijklmnop', 1, 'hash abcdefghij'],
    'no hash to show instead' => [null, '203.0.113.5', null, 1, 'hash '],
]);

it('signs a manifest with a key of its own and forgives only the layout of a signature', function (): void {
    config(['app.key' => 'base64:example']);
    $signature = hash_hmac('sha256', 'manifest', 'rollcall-export|base64:example');

    expect(ExportSigner::sign('manifest'))->toBe($signature)
        ->and(ExportSigner::verify('manifest', ' '.strtoupper($signature)."\n"))->toBeTrue()
        ->and(ExportSigner::verify('manifest!', $signature))->toBeFalse()
        ->and(ExportSigner::rowsHash([['url' => 'https://example.org/a', 'name' => 'Café']]))
        ->toBe(hash('sha256', '[{"url":"https://example.org/a","name":"Café"}]'));
});

it('reads a scope from its stored value and writes it back', function (): void {
    [$install] = makeInstall();
    $site = $install->site(3);

    $installScope = Scope::parse('install:'.$install->id);
    $siteScope = Scope::parse('site:'.$site->id);

    expect([$installScope->installId, $installScope->siteId, $installScope->blogId, $installScope->isAll()])->toBe([$install->id, null, null, false])
        ->and($installScope->value())->toBe('install:'.$install->id)
        ->and([$siteScope->installId, $siteScope->siteId, $siteScope->blogId])->toBe([$install->id, $site->id, 3])
        ->and($siteScope->value())->toBe('site:'.$site->id)
        ->and(Scope::current()->isAll())->toBeTrue();

    foreach (['', 'install:999999', 'site:999999', 'install:99999999999999999999', 'site:99999999999999999999', 'install:x', 'other'] as $value) {
        expect(Scope::parse($value)->isAll())->toBeTrue()->and(Scope::parse($value)->value())->toBe('');
    }

    session()->put(Scope::SESSION_KEY, 'site:'.$site->id);
    expect(Scope::current()->siteId)->toBe($site->id);
});

it('filters each kind of query by the scope, and leaves it alone with none', function (): void {
    $install = new Scope(installId: 5);
    $site = new Scope(installId: 5, siteId: 8, blogId: 3);
    $all = new Scope;
    $sql = fn (string $method, Scope $scope, string $table): array => [
        ($query = $scope->$method(DB::table($table)))->toSql(), $query->getBindings(),
    ];

    expect($sql('applyToEvents', $site, 'events'))->toBe(['select * from "events" where "events"."site_id" = ?', [8]])
        ->and($sql('applyToEvents', $install, 'events'))->toBe(['select * from "events" where "events"."install_id" = ?', [5]])
        ->and($sql('applyToEvents', $all, 'events'))->toBe(['select * from "events"', []])
        ->and($sql('applyToSessions', $install, 'sessions'))->toBe(['select * from "sessions" where "sessions"."install_id" = ?', [5]])
        ->and($sql('applyToSessions', $all, 'sessions'))->toBe(['select * from "sessions"', []])
        ->and($sql('applyToSessions', $site, 'sessions')[0])->toContain('exists (select 1 from "accounts" where "accounts"."id" = "sessions"."account_id" and jsonb_exists(accounts.roles_by_blog, ?))')
        ->and($sql('applyToSessions', $site, 'sessions')[1])->toBe([5, '3'])
        ->and($sql('applyToSignals', $install, 'signals')[0])->toContain('exists (select 1 from "accounts" where "accounts"."identity_id" = "signals"."identity_id"')
        ->and($sql('applyToSignals', $all, 'signals'))->toBe(['select * from "signals"', []])
        ->and($sql('applyToInstalls', $install, 'installs'))->toBe(['select * from "installs" where "id" = ?', [5]])
        ->and($sql('applyToInstalls', $all, 'installs'))->toBe(['select * from "installs"', []]);
});

it('lists accounts for each list, within the scope', function (): void {
    $this->freezeSecond();
    [$install] = makeInstall();
    [$other] = makeInstall(['name' => 'Example Library', 'url' => 'https://library.example.org']);
    $person = Identity::create(['display_name' => 'Rae Marlowe']);
    $pair = Identity::create(['display_name' => 'Tunde Okafor']);
    $three = ['1' => ['editor'], '2' => ['author'], '3' => ['author']];

    supportAccount($install->id, 1, ['identity_id' => $person->id, 'roles_by_blog' => $three, 'last_login_at' => now()->subDays(120)->subSecond()]);
    supportAccount($other->id, 2, ['identity_id' => $pair->id, 'roles_by_blog' => ['1' => ['editor'], '2' => ['editor']], 'last_login_at' => now()->subDays(120)]);
    supportAccount($install->id, 3, ['last_login_at' => now()->subDays(180)->subSecond(), 'roles_by_blog' => ['2' => ['editor']]]);
    supportAccount($install->id, 4, ['last_login_at' => now()->subDays(180)]);

    $logins = fn (string $list, ?Scope $scope = null): array => AccountLists::get($list, $scope ?? new Scope)->pluck('user_login')->all();
    $multi = AccountLists::get('multi_site', new Scope);

    expect($logins('stale120'))->toBe(['user03', 'user04', 'user01'])
        ->and($logins('stale180'))->toBe(['user03'])
        ->and($logins('multi_site'))->toBe(['user01'])
        ->and($multi[0]->relationLoaded('install'))->toBeTrue()
        ->and($multi[0]->relationLoaded('identity'))->toBeTrue()
        ->and($logins('stale120', new Scope(installId: $install->id, siteId: 1, blogId: 2)))->toBe(['user03', 'user01'])
        ->and(AccountLists::get('stale120', new Scope(installId: $install->id, siteId: 1, blogId: 2))->keys()->all())->toBe([0, 1])
        ->and($logins('stale120', new Scope(installId: $other->id)))->toBe([])
        ->and($logins('no such list'))->toBe([]);
});
