<?php

use App\Jobs\ApplyRetention;
use App\Mail\AlertMail;
use App\Models\AlertNotification;
use App\Models\Heartbeat;
use App\Models\Install;
use App\Models\User;
use App\Services\AlertDispatcher;
use App\Services\SignalEngine;
use App\Support\ExportSigner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Runs a command for real and returns its exit status and every line it printed.
 *
 * @return array{0: int, 1: list<string>}
 */
function cmdRun(string $command, array $parameters = []): array
{
    $status = Artisan::call($command, $parameters);
    $output = rtrim(str_replace("\r\n", "\n", Artisan::output()), "\n");

    return [$status, $output === '' ? [] : explode("\n", $output)];
}

/** @return list<list<string>> The cells of each table row a command printed, the header first. */
function cmdTable(array $lines): array
{
    return array_values(array_map(
        fn (string $line): array => array_map(trim(...), explode('|', trim($line, '|'))),
        array_filter($lines, fn (string $line): bool => str_starts_with($line, '|')),
    ));
}

// ---- rollcall:db-grant ----

it('grants the app login with these statements, and says what it did', function (): void {
    DB::statement('create role rollcall_cmd_app nologin');
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    [$status, $out] = cmdRun('rollcall:db-grant', ['--app-role' => 'rollcall_cmd_app']);

    expect([$status, $out])->toBe([0, ['Granted "rollcall_cmd_app": read and write on all tables except events and dashboard_audit, which it can only read and add to.']])
        ->and(array_values(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'grant ') || str_starts_with($s, 'revoke '))))->toBe([
            'grant usage on schema public to "rollcall_cmd_app"',
            'grant select, insert, update, delete on all tables in schema public to "rollcall_cmd_app"',
            'revoke update, delete, truncate on "events", "dashboard_audit" from "rollcall_cmd_app"',
            'revoke truncate on all tables in schema public from "rollcall_cmd_app"',
            'grant usage, select on all sequences in schema public to "rollcall_cmd_app"',
        ]);
});

it('grants nothing, and says why, when it should not', function (Closure $arrange, string $role, int $status, string $message): void {
    $arrange();
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $login = $role === 'owner' ? DB::selectOne('select current_user as u')->u : $role;

    expect(cmdRun('rollcall:db-grant', ['--app-role' => $login]))->toBe([$status, [str_replace('{login}', $login, $message)]])
        ->and(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'grant ')))->toBe([]);
})->with([
    'not PostgreSQL' => [fn () => config(['database.connections.cmd_lite' => ['driver' => 'sqlite', 'database' => ':memory:'], 'rollcall.owner_connection' => 'cmd_lite']), 'rollcall_cmd_app', 1, 'This command is for PostgreSQL.'],
    'an odd name' => [fn (): null => null, 'Bad Name', 1, 'The app login name must be lowercase letters, digits, and underscores.'],
    'the owner itself' => [fn (): null => null, 'owner', 0, 'The app login and the owner login are both "{login}". Nothing to grant: set DB_OWNER_USERNAME to a separate login first.'],
    'no such login' => [fn (): null => null, 'rollcall_cmd_nobody', 1, 'No database login named "rollcall_cmd_nobody". Create it first (see docs/deploy-forge.md).'],
]);

// ---- rollcall:install-create, install-disable, install-rotate-key ----

it('registers an install and prints what its wp-config.php needs', function (): void {
    config(['app.url' => 'https://hub.example.org/']);

    [$status, $out] = cmdRun('rollcall:install-create', ['name' => 'Example Clinic', 'url' => 'https://clinic.example.org//', '--environment' => 'staging']);
    $install = Install::query()->sole();

    expect([$status, $out])->toBe([0, [
        "Registered install {$install->public_id} (Example Clinic).",
        "Add these to that site's wp-config.php. The key is not shown again.",
        '',
        "define( 'ROLLCALL_HUB_URL', 'https://hub.example.org' );",
        "define( 'ROLLCALL_INSTALL_KEY', '{$install->key}' );",
    ]])
        ->and($install->only(['name', 'url', 'environment']))->toBe(['name' => 'Example Clinic', 'url' => 'https://clinic.example.org', 'environment' => 'staging']);
});

it('registers an install with an empty name and URL when handed none', function (): void {
    [$status] = cmdRun('rollcall:install-create', ['name' => null, 'url' => null]);

    expect($status)->toBe(0)
        ->and(Install::query()->sole()->only(['name', 'url', 'environment']))->toBe(['name' => '', 'url' => '', 'environment' => 'production']);
});

it('accepts each of the three environments', function (string $environment): void {
    [$status] = cmdRun('rollcall:install-create', ['name' => 'Example Clinic', 'url' => 'https://clinic.example.org', '--environment' => $environment]);

    expect($status)->toBe(0)
        ->and(Install::query()->sole()->environment)->toBe($environment);
})->with(['production', 'staging', 'development']);

it('refuses an environment it does not know', function (): void {
    expect(cmdRun('rollcall:install-create', ['name' => 'Example Clinic', 'url' => 'https://clinic.example.org', '--environment' => 'test']))
        ->toBe([1, ['Environment must be production, staging, or development.']])
        ->and(Install::query()->count())->toBe(0);
});

it('disables an install and turns it back on, saying which', function (): void {
    $this->freezeSecond();
    [$install] = makeInstall(['name' => 'Example Clinic']);

    expect(cmdRun('rollcall:install-disable', ['install' => $install->public_id]))
        ->toBe([0, ['Example Clinic is disabled. The hub now refuses its requests (401); events already stored stay until retention removes them.']])
        ->and($install->refresh()->disabled_at->timestamp)->toBe(now()->timestamp)
        ->and(cmdRun('rollcall:install-disable', ['install' => $install->public_id, '--enable' => true]))
        ->toBe([0, ['Example Clinic is accepted again. Its agent resumes with its next run.']])
        ->and($install->refresh()->disabled_at)->toBeNull();
});

it('gives an install a new key and prints it', function (): void {
    [$install, $key] = makeInstall(['name' => 'Example Clinic']);

    [$status, $out] = cmdRun('rollcall:install-rotate-key', ['install' => $install->public_id]);
    $new = $install->refresh()->key;

    expect([$status, $out])->toBe([0, [
        'New key for Example Clinic. Replace ROLLCALL_INSTALL_KEY in wp-config.php:',
        "define( 'ROLLCALL_INSTALL_KEY', '{$new}' );",
    ]])->and($new)->not->toBe($key);
});

it('changes nothing for an install it does not know', function (string $command): void {
    [$install, $key] = makeInstall();

    expect(cmdRun($command, ['install' => 'nosuchinstall']))->toBe([1, ['No install with that ID.']])
        ->and($install->refresh()->only(['key', 'disabled_at']))->toBe(['key' => $key, 'disabled_at' => null]);
})->with(['rollcall:install-disable', 'rollcall:install-rotate-key']);

// ---- rollcall:retention ----

it('prints a table of what retention touched', function (array $options, string $heading): void {
    $rows = [];
    foreach (new ApplyRetention(true)->handle() as $what => $count) {
        $rows[] = [str_replace('_', ' ', $what), (string) $count];
    }

    [$status, $out] = cmdRun('rollcall:retention', $options);

    expect([$status, $out[0]])->toBe([0, $heading])
        ->and(cmdTable($out))->toBe([['What', 'Rows'], ...$rows])
        ->and($rows)->toContain(['authentication identity events', '0']);
})->with([
    'for real' => [[], 'Retention applied. Rows affected:'],
    'a dry run' => [['--dry-run' => true], 'Dry run. Nothing changed. Rows that would be affected:'],
]);

it('takes any truthy value handed to the dry run flag', function (): void {
    expect(cmdRun('rollcall:retention', ['--dry-run' => ['x']])[1][0])->toBe('Dry run. Nothing changed. Rows that would be affected:');
});

// ---- rollcall:signals ----

/**
 * Stands in for the engine, expecting one run from the given time.
 *
 * @param  list<array{kind: string}>  $created
 * @param  list<string>  $failed
 */
function cmdEngine(?Carbon $from, array $created = [], int $touched = 0, array $failed = []): void
{
    test()->mock(SignalEngine::class)->shouldReceive('run')->once()
        ->withArgs(fn (?Carbon $now, ?Carbon $back = null): bool => ! $now instanceof Carbon && $back?->toIso8601String() === $from?->toIso8601String())
        ->andReturn(['created' => $created, 'touched' => $touched, 'failed' => $failed]);
}

it('counts the new signals by kind and sends their alerts', function (): void {
    $this->freezeTime();
    $created = [['kind' => 'stale_admin'], ['kind' => 'new_network'], ['kind' => 'stale_admin']];
    cmdEngine(null, $created, 7);
    $this->mock(AlertDispatcher::class)->shouldReceive('dispatch')->once()
        ->withArgs(fn (array $sent, ?Carbon $since): bool => $sent === $created && $since?->equalTo(now()->subDays(7)) === true)->andReturn(2);

    expect(cmdRun('rollcall:signals'))->toBe([0, [
        '3 new signals, 7 findings checked, 2 alerts sent.',
        '  new_network: 1',
        '  stale_admin: 2',
    ]]);
});

it('looks back whole days, and sends nothing when told not to', function (string $days): void {
    $this->freezeTime();
    cmdEngine(now()->subDay(), [['kind' => 'new_network']], 1);
    $alerts = $this->mock(AlertDispatcher::class);
    $alerts->shouldNotReceive('dispatch');
    $alerts->shouldReceive('suppress')->once()->with([['kind' => 'new_network']]);

    expect(cmdRun('rollcall:signals', ['--backfill-days' => $days, '--no-alerts' => true]))->toBe([0, [
        '1 new signals, 1 findings checked, 0 alerts sent.',
        '  new_network: 1',
    ]]);
})->with(['1']);

it('leaves a backfill to the two-hour limit on what is sent', function (): void {
    $this->freezeTime();
    cmdEngine(now()->subDays(30), [['kind' => 'new_network']], 1);
    $this->mock(AlertDispatcher::class)->shouldReceive('dispatch')->once()->with([['kind' => 'new_network']], null)->andReturn(0);

    expect(cmdRun('rollcall:signals', ['--backfill-days' => '30'])[0])->toBe(0);
});

it('names each rule that failed, and fails', function (): void {
    cmdEngine(null, [], 4, ['off_hours', 'broad_admin']);
    $this->mock(AlertDispatcher::class)->shouldReceive('dispatch')->once()->andReturn(0);

    expect(cmdRun('rollcall:signals'))->toBe([1, [
        '0 new signals, 4 findings checked, 0 alerts sent.',
        'The rule off_hours failed; the error is in the log.',
        'The rule broad_admin failed; the error is in the log.',
    ]]);
});

// ---- rollcall:alerts ----

it('warns by itself when the signal rules stop, once for each stoppage', function (): void {
    $this->travelTo(Carbon::parse('2026-12-11 18:00:00', 'UTC'));
    Mail::fake();
    Heartbeat::beat(Heartbeat::SIGNALS, now()->subHours(5));

    expect(cmdRun('rollcall:alerts'))->toBe([0, ['The signal rules last finished Dec 11, 7:00 am Central.', '1 alerts sent.']])
        ->and(cmdRun('rollcall:alerts')[1][1])->toBe('0 alerts sent.');
    Mail::assertSent(AlertMail::class, fn (AlertMail $m): bool => $m->subjectLine === '[Roll Call] Alert checks have stopped'
        && $m->url === route('alerts')
        && $m->body === 'Roll Call last finished checking for alerts Dec 11, 7:00 am Central. Nothing new has been found since. Check that Horizon is running. When it is, Roll Call checks what it missed, up to 26 hours back; for longer, run "php artisan rollcall:signals --backfill-days=N".');

    expect(AlertNotification::query()->sole()->dedupe_key)->toBe('stopped:'.now()->subHours(5)->getTimestamp());

    // Running again, then stopped again.
    Heartbeat::beat(Heartbeat::SIGNALS, now()->subMinutes(30));
    cmdRun('rollcall:alerts');
    Mail::assertSent(AlertMail::class, 2);
});

it('says nothing while the signal rules run, or before they ever have', function (?int $minutes): void {
    $this->freezeSecond();
    Mail::fake();
    if ($minutes !== null) {
        Heartbeat::beat(Heartbeat::SIGNALS, now()->subMinutes($minutes));
    }

    expect(cmdRun('rollcall:alerts'))->toBe([0, ['0 alerts sent.']]);
})->with(['never' => [null], 'just now' => [0], 'twenty minutes' => [20]]);

it('is scheduled apart from the queue', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e): bool => str_contains((string) $e->command, 'rollcall:alerts'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('*/5 * * * *');
});

it('runs nothing for a backfill that is not a whole number of days', function (string $days): void {
    $this->mock(SignalEngine::class)->shouldNotReceive('run');

    expect(cmdRun('rollcall:signals', ['--backfill-days' => $days]))->toBe([1, ['--backfill-days must be a whole number of days, 1 or more.']]);
})->with(['all', '1.5', '0', '-1', '', '99999999999999999999']);

// ---- rollcall:totp-code ----

it('prints no code outside the local environment', function (): void {
    User::factory()->create(['email' => 'nhale@example.org']);

    expect(cmdRun('rollcall:totp-code', ['email' => 'nhale@example.org']))->toBe([1, ['This command only runs when APP_ENV=local.']]);
});

it('prints no code for an email with no authenticator', function (string $email): void {
    app()->detectEnvironment(fn (): string => 'local');
    User::factory()->create(['email' => 'tokafor@example.org', 'totp_secret' => null]);

    expect(cmdRun('rollcall:totp-code', ['email' => $email]))->toBe([1, ['No user with an authenticator for that email.']]);
})->with(['tokafor@example.org', 'nobody@example.org']);

// ---- rollcall:user-create and rollcall:user-totp ----

/** @return list<string> The two lines that hand over a user's authenticator. */
function cmdAuthenticator(User $user): array
{
    return [
        "Authenticator secret: {$user->totp_secret}",
        'otpauth URI: '.new Google2FA()->getQRCodeUrl('Roll Call', $user->email, (string) $user->totp_secret),
    ];
}

it('creates a user and shows the generated password once', function (array $options): void {
    $this->freezeSecond();

    [$status, $out] = cmdRun('rollcall:user-create', ['email' => 'NHale@Example.org', 'name' => 'Noor Hale'] + $options);
    $user = User::query()->sole();
    $password = substr($out[1], strlen('Password: '));

    expect($status)->toBe(0)
        ->and($out)->toBe(['Created auditor nhale@example.org.', "Password: {$password}", ...cmdAuthenticator($user)])
        ->and($password)->toMatch('/^[A-Za-z0-9]{20}$/')
        ->and(Hash::check($password, $user->password))->toBeTrue()
        ->and($user->only(['email', 'name', 'role']))->toBe(['email' => 'nhale@example.org', 'name' => 'Noor Hale', 'role' => 'auditor'])
        ->and($user->totp_secret)->toHaveLength(32)
        ->and($user->totp_confirmed_at->timestamp)->toBe(now()->timestamp);
})->with([
    'no password' => [[]],
    'an empty one' => [['--password' => '']],
]);

it('creates a user with the role and password it is given, and does not repeat the password', function (): void {
    [$status, $out] = cmdRun('rollcall:user-create', ['email' => 'nhale@example.org', 'name' => 'Noor Hale', '--role' => 'operator', '--password' => 'correct horse battery']);
    $user = User::query()->sole();

    expect([$status, $out])->toBe([0, ['Created operator nhale@example.org.', ...cmdAuthenticator($user)]])
        ->and($user->role)->toBe('operator')
        ->and(Hash::check('correct horse battery', $user->password))->toBeTrue();
});

it('creates no user without a usable email and name, and says why', function (?string $email, ?string $name, array $why): void {
    expect(cmdRun('rollcall:user-create', ['email' => $email, 'name' => $name]))->toBe([1, $why])
        ->and(User::query()->count())->toBe(0);
})->with([
    'neither' => [null, null, ['The email field is required.', 'The name field is required.']],
    'an empty email' => ['', 'Noor Hale', ['The email field is required.']],
    'a malformed email' => ['nobody', 'Noor Hale', ['The email field must be a valid email address.']],
    'an email past the column' => [str_repeat('a', 244).'@example.org', 'Noor Hale', ['The email field must be a valid email address.', 'The email field must not be greater than 255 characters.']],
    'an empty name' => ['nhale@example.org', '', ['The name field is required.']],
    'a blank name' => ['nhale@example.org', '  ', ['The name field is required.']],
    'a name past the column' => ['nhale@example.org', str_repeat('n', 256), ['The name field must not be greater than 255 characters.']],
]);

it('takes a single role configured as text', function (): void {
    config(['rollcall.roles' => 'auditor']);

    expect(cmdRun('rollcall:user-create', ['email' => 'nhale@example.org', 'name' => 'Noor Hale'])[0])->toBe(0);
});

it('creates no user for a role it does not know', function (): void {
    expect(cmdRun('rollcall:user-create', ['email' => 'nhale@example.org', 'name' => 'Noor Hale', '--role' => 'admin']))
        ->toBe([1, ['Role must be one of: operator, reviewer, auditor']])
        ->and(User::query()->count())->toBe(0);
});

it('creates no second user for an email, in either case', function (): void {
    User::factory()->create(['email' => 'nhale@example.org']);

    expect(cmdRun('rollcall:user-create', ['email' => 'NHale@example.org', 'name' => 'Noor Hale']))
        ->toBe([1, ['A user with that email already exists.']])
        ->and(User::query()->count())->toBe(1);
});

it('issues a new authenticator secret and shows it', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create(['email' => 'nhale@example.org', 'totp_confirmed_at' => now()->subYear()]);
    $old = $user->totp_secret;

    [$status, $out] = cmdRun('rollcall:user-totp', ['email' => 'NHale@Example.org']);
    $user->refresh();

    expect([$status, $out])->toBe([0, ['New authenticator secret for nhale@example.org. The old one no longer works, and every sign-in made before now ends on its next request.', ...cmdAuthenticator($user)]])
        ->and($user->totp_secret)->not->toBe($old)->toHaveLength(32)
        ->and($user->totp_confirmed_at->timestamp)->toBe(now()->timestamp);
});

it('issues no secret for an email it does not know', function (): void {
    expect(cmdRun('rollcall:user-totp', ['email' => 'nobody@example.org']))->toBe([1, ['No user with that email.']]);
});

it('reads no email as the empty one', function (string $command): void {
    app()->detectEnvironment(fn (): string => 'local');
    User::factory()->create(['email' => '']);

    expect(cmdRun($command, ['email' => null])[0])->toBe(0);
})->with(['rollcall:totp-code', 'rollcall:user-totp']);

// ---- rollcall:verify-export ----

const CMD_NOT_AN_EXPORT = 'Not valid: this is not a Roll Call JSON export (manifest, signature, or events missing).';
const CMD_NOT_VALID = 'Not valid: the manifest was changed, was produced elsewhere, or the hub key has been rotated since.';
const CMD_NOT_A_MANIFEST = 'Not valid: the manifest is not a JSON export manifest.';
const CMD_ROWS_CHANGED = 'Not valid: the signature is good, but rows or batch hashes were changed, added, or removed after export.';
const CMD_DIGESTS = 'Not valid: the signature is good, but row hashes or batch digests do not match the manifest.';

/** Verifies a file holding exactly this text. */
function cmdVerifyFile(string $body): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'rc-cmd-');
    file_put_contents($path, $body);
    try {
        return cmdRun('rollcall:verify-export', ['--json' => $path]);
    } finally {
        unlink($path);
    }
}

/**
 * Verifies an export this hub signed, made of the given rows. `$manifest` changes the signed
 * manifest, and `$listed` is the unsigned batches list beside it.
 */
function cmdVerifySigned(array $events, array $manifest = [], mixed $listed = null): array
{
    $text = (string) json_encode($manifest + ['format' => 'json', 'rows' => count($events), 'events_sha256' => ExportSigner::rowsHash($events)]);

    return cmdVerifyFile((string) json_encode(['manifest' => $text, 'signature' => ExportSigner::sign($text), 'events' => $events] + ($listed === null ? [] : ['batches' => $listed])));
}

function cmdValid(int $rows): array
{
    return [0, ["Valid: this hub produced this export, and none of its {$rows} rows has been changed."]];
}

it('asks for both the manifest and the signature', function (array $arguments): void {
    expect(cmdRun('rollcall:verify-export', $arguments))->toBe([1, ['Give the manifest and signature from a PDF summary, or --json=path for a JSON export.']]);
})->with([
    'neither' => [[]],
    'no signature' => [['manifest' => 'text']],
    'no manifest' => [['signature' => 'abc']],
]);

it("says whether a summary is this hub's", function (): void {
    expect(cmdRun('rollcall:verify-export', ['manifest' => 'text', 'signature' => ExportSigner::sign('text')]))
        ->toBe([0, ['Valid: this hub produced this manifest, and it has not been changed.']])
        ->and(cmdRun('rollcall:verify-export', ['manifest' => 'text', 'signature' => ExportSigner::sign('other')]))
        ->toBe([1, [CMD_NOT_VALID]]);
});

it('says it cannot read a path that is no file', function (string $path): void {
    expect(cmdRun('rollcall:verify-export', ['--json' => $path]))->toBe([1, ["Cannot read {$path}."]]);
})->with([
    'nothing there' => [fn (): string => sys_get_temp_dir().'/rc-cmd-no-such-file'],
    'a directory' => [fn (): string => sys_get_temp_dir().DIRECTORY_SEPARATOR.'.'],
]);

it('reads JSON nested up to 63 levels deep', function (int $depth, string $message): void {
    expect(cmdVerifyFile(str_repeat('[', $depth).str_repeat(']', $depth)))->toBe([1, [$message]]);
})->with([
    [63, CMD_NOT_AN_EXPORT],
    [64, 'Not valid: the file is not JSON.'],
]);

it('refuses a file that lacks part of an export', function (string $body): void {
    expect(cmdVerifyFile($body))->toBe([1, [CMD_NOT_AN_EXPORT]]);
})->with([
    'a bare number' => ['5'],
    'no manifest' => ['{"signature":"a","events":[]}'],
    'a manifest that is not text' => ['{"manifest":["a"],"signature":"a","events":[]}'],
    'no signature' => ['{"manifest":"a","events":[]}'],
    'no events' => ['{"manifest":"a","signature":"a"}'],
    'events that are not a list' => ['{"manifest":"a","signature":"a","events":{"a":1}}'],
]);

it("stops at a signature that is not this hub's", function (): void {
    $text = (string) json_encode(['format' => 'json', 'rows' => 0, 'events_sha256' => ExportSigner::rowsHash([])]);

    expect(cmdVerifyFile((string) json_encode(['manifest' => $text, 'signature' => ExportSigner::sign('other'), 'events' => []])))
        ->toBe([1, [CMD_NOT_VALID]]);
});

it('refuses a signed manifest that is not a JSON export manifest', function (string $manifest): void {
    expect(cmdVerifyFile((string) json_encode(['manifest' => $manifest, 'signature' => ExportSigner::sign($manifest), 'events' => []])))
        ->toBe([1, [CMD_NOT_A_MANIFEST]]);
})->with([
    'not an object' => ['5'],
    'another format' => ['{"format":"csv","events_sha256":"a"}'],
    'no row hash' => ['{"format":"json"}'],
]);

it('refuses rows or batches that differ from the signed manifest', function (array $manifest, array $events, mixed $listed): void {
    expect(cmdVerifySigned($events, $manifest, $listed))->toBe([1, [CMD_ROWS_CHANGED]]);
})->with([
    'another row count' => [['rows' => 3], [], null],
    'a row from an unlisted batch' => [['batches' => ['A:1']], [['batch_id' => 'B', 'batch_body_sha256' => '2']], null],
    'a batch list that differs' => [['batches' => ['A:1']], [], [['id' => 'A', 'body_sha256' => '2']]],
]);

it('refuses a batch field that is not text', function (array $events, mixed $listed): void {
    expect(cmdVerifySigned($events, ['batches' => ['']], $listed))->toBe([1, [CMD_ROWS_CHANGED]]);
})->with([
    "a row's batch ID" => [[['batch_id' => [1]]], null],
    "a row's batch hash" => [[['batch_body_sha256' => ['a' => 1]]], null],
    "a listed batch's ID" => [[], [['id' => [1]]]],
    "a listed batch's hash" => [[], [['body_sha256' => [1]]]],
]);

it('reads a missing batch field or a row that is no object as empty', function (mixed $row, string $pair): void {
    expect(cmdVerifySigned([$row], ['batches' => [$pair]]))->toBe(cmdValid(1));
})->with([
    'a row with neither field' => [['event' => 'x'], ':'],
    'a row that is a number' => [5, ''],
]);

it('reads a missing batch field or a listed batch that is no object as empty in the list too', function (mixed $batch, string $pair): void {
    expect(cmdVerifySigned([], ['batches' => [$pair]], [$batch]))->toBe(cmdValid(0));
})->with([
    'a batch with neither field' => [['note' => 'x'], ':'],
    'a batch that is a number' => [5, ''],
]);

it('reads a single batch written as text', function (): void {
    expect(cmdVerifySigned([], ['batches' => 'A:1']))->toBe(cmdValid(0));
});

it('accepts rows whose digests match the manifest', function (array $manifest, array $events, mixed $listed): void {
    expect(cmdVerifySigned($events, $manifest, $listed))->toBe(cmdValid(count($events)));
})->with([
    'a hashed row' => [['batches' => ['A:'], 'events_digests' => ['A:d1']], [['batch_id' => 'A', 'batch_events_digest' => 'd1', 'row_hash' => str_repeat('a', 64)]], null],
    'a batch from before digests' => [['batches' => ['A:'], 'events_digests' => []], [['batch_id' => 'A']], null],
    'a digest holding a colon' => [['batches' => ['A:'], 'events_digests' => ['A:d:1']], [['batch_id' => 'A', 'batch_events_digest' => 'd:1', 'row_hash' => str_repeat('a', 64)]], null],
    'a pair with no digest' => [['batches' => ['A:'], 'events_digests' => ['A']], [['batch_id' => 'A', 'batch_events_digest' => '', 'row_hash' => str_repeat('a', 64)]], null],
    'a row with no batch ID' => [['batches' => [':'], 'events_digests' => [':d1']], [['batch_events_digest' => 'd1', 'row_hash' => str_repeat('a', 64)]], null],
    'a listed batch with no ID' => [['batches' => [':'], 'events_digests' => [':d1']], [], [['events_digest' => 'd1']]],
    'a single digest written as text' => [['batches' => ['A:'], 'events_digests' => 'A:d1'], [['batch_id' => 'A', 'batch_events_digest' => 'd1', 'row_hash' => str_repeat('a', 64)]], null],
]);

it('refuses rows whose digests do not match the manifest', function (array $manifest, array $events): void {
    expect(cmdVerifySigned($events, $manifest))->toBe([1, [CMD_DIGESTS]]);
})->with([
    'a row that is a number' => [['batches' => [''], 'events_digests' => []], [5]],
    'another digest' => [['batches' => ['A:'], 'events_digests' => ['A:d1']], [['batch_id' => 'A', 'batch_events_digest' => 'd2', 'row_hash' => str_repeat('a', 64)]]],
    'a hash that is not one' => [['batches' => ['A:'], 'events_digests' => ['A:d1']], [['batch_id' => 'A', 'batch_events_digest' => 'd1', 'row_hash' => 'nothex']]],
    'no hash in a hashed batch' => [['batches' => ['A:'], 'events_digests' => ['A:d1']], [['batch_id' => 'A', 'batch_events_digest' => 'd1']]],
    'a hash in a batch from before digests' => [['batches' => ['A:'], 'events_digests' => []], [['batch_id' => 'A', 'row_hash' => str_repeat('a', 64)]]],
]);

// ---- rollcall:verify-integrity ----

/** One index entry. */
function cmdEntry(int $position, string $class = 'content', int $daysOld = 1): array
{
    return [$position, $class, now()->subDays($daysOld)->utc()->format('Y-m-d\TH:i:s.u\Z'), str_repeat('a', 64)];
}

/** The digest the command computes over an index. */
function cmdDigest(array $index): string
{
    $lines = '';
    foreach ($index as $entry) {
        [$position, $class, $at, $hash] = array_values((array) $entry) + [null, null, null, null];
        $lines .= (int) $position.' '.$class.' '.$at.' '.$hash."\n";
    }

    return hash('sha256', $lines);
}

/** A stored batch with no event rows, whose digest is over the given index. */
function cmdBatch(array|string $index, ?int $count = null, ?string $digest = null): string
{
    [$install] = makeInstall();
    $id = strtolower((string) Str::ulid());
    DB::table('batches')->insert([
        'id' => $id, 'install_id' => $install->id, 'stream' => 'events', 'sequence' => 1, 'body_hash' => hash('sha256', $id),
        'signature' => str_repeat('c', 64), 'item_count' => 1, 'received_at' => '2026-09-01 12:00:00', 'status' => 'processed',
        'row_index' => is_string($index) ? $index : json_encode($index),
        'event_count' => $count ?? count((array) $index),
        'events_digest' => $digest ?? cmdDigest((array) $index),
    ]);

    return $id;
}

/** Runs the check and returns its exit status, the table rows, and the lines after them. */
function cmdIntegrity(array $options = []): array
{
    [$status, $lines] = cmdRun('rollcall:verify-integrity', $options);

    return [$status, cmdTable($lines), array_values(array_filter($lines, fn (string $l): bool => ! str_starts_with($l, '|') && ! str_starts_with($l, '+')))];
}

/** The detail the check gives for the only batch it reports. */
function cmdDetail(): array
{
    $rows = cmdIntegrity()[1];

    return [$rows[1][2], $rows[1][3]];
}

const CMD_HEAD = ['Batch', 'Received (UTC)', 'Status', 'Detail'];
const CMD_NO_MATCH = ['edited', 'the batch index no longer matches its digest'];

it('tables each batch that is not ok, then says it is not valid', function (): void {
    $id = cmdBatch([cmdEntry(3)]);
    $received = DB::table('batches')->value('received_at');

    expect(cmdIntegrity())->toBe([1, [CMD_HEAD, [$id, $received, 'edited', 'deleted before their retention period: positions 3']], [
        '1 batches: 0 ok, 0 pruned by retention, 0 unhashed (before digests), 1 edited.',
        'Not valid: stored events no longer match their hashes. See the edited batches above.',
    ]]);
});

it('counts one row past its period as pruned', function (): void {
    cmdBatch([cmdEntry(0, 'content', 4000)]);

    [$status, $rows, $after] = cmdIntegrity();

    expect([$status, $rows[1][2], $rows[1][3], $after])->toBe([0, 'pruned', '1 of 1 rows removed after their retention period', [
        '1 batches: 0 ok, 1 pruned by retention, 0 unhashed (before digests), 0 edited.',
        'Valid: every hashed row matches, and every missing row is past its retention period.',
    ]]);
});

it('keeps sign-in and identity events longer than the rest', function (string $class, string $status): void {
    config(['rollcall.retention.authentication_identity_events' => 730, 'rollcall.retention.other_events' => 180]);
    cmdBatch([cmdEntry(0, $class, 400)]);

    expect(cmdDetail()[0])->toBe($status);
})->with([['authentication', 'edited'], ['identity', 'edited'], ['content', 'pruned']]);

it('reads the index as far as seven levels deep', function (int $levels, array $detail): void {
    // The index and its entry are two levels; the fifth member of the entry holds the rest.
    $deep = [];
    for ($i = 3; $i < $levels; $i++) {
        $deep = [$deep];
    }

    cmdBatch([[...cmdEntry(0), $deep]]);

    expect(cmdDetail())->toBe($detail);
})->with([
    'seven' => [7, ['edited', 'the batch index is malformed']],
    'eight' => [8, CMD_NO_MATCH],
]);

it('reads an object keyed from zero as a list', function (): void {
    $entry = cmdEntry(3);
    cmdBatch('{"0":'.json_encode($entry).'}', 1, cmdDigest([$entry]));

    expect(cmdDetail())->toBe(['edited', 'deleted before their retention period: positions 3']);
});

it('rejects an index that is not a list, even with a matching digest', function (string $index): void {
    cmdBatch($index, 1, cmdDigest([cmdEntry(0)]));

    expect(cmdDetail())->toBe(CMD_NO_MATCH);
})->with([
    'an object with other keys' => [fn (): string => '{"x":'.json_encode(cmdEntry(0)).'}'],
    'a number' => ['5'],
]);

it('calls an entry malformed unless it is a list of four', function (Closure $shape): void {
    $entry = $shape(cmdEntry(0));
    cmdBatch([$entry]);

    expect(cmdDetail())->toBe(['edited', 'the batch index is malformed']);
})->with([
    'three members' => [fn (array $e): array => array_slice($e, 0, 3)],
    'five members' => [fn (array $e): array => [...$e, 'x']],
    'named members' => [fn (array $e): array => array_combine(['a', 'b', 'c', 'd'], $e)],
]);

it('names the rows of a batch that lost its digest', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent(), sampleEvent()]]))->assertStatus(202);
    $ids = DB::table('events')->orderBy('batch_position')->pluck('id')->implode(', ');
    DB::unprepared('ALTER TABLE batches DISABLE TRIGGER batches_sealed');
    DB::table('batches')->update(['events_digest' => null]);
    DB::unprepared('ALTER TABLE batches ENABLE TRIGGER batches_sealed');

    expect(cmdDetail())->toBe(['edited', 'batch digest missing; hashed rows '.$ids]);
});

it('says --since is not a date', function (string $since): void {
    expect(cmdRun('rollcall:verify-integrity', ['--since' => $since]))->toBe([1, ['--since is not a date.']]);
})->with(['not a date', '', '  ', "\0"]);

it('reads batches two hundred at a time', function (): void {
    cmdBatch([cmdEntry(0)]);
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    cmdRun('rollcall:verify-integrity');

    expect(array_filter($sql, fn (string $s): bool => str_contains($s, 'from "batches"') && str_ends_with($s, 'limit 200')))->toHaveCount(1);
});

it('prints the code and the seconds left, whatever the case of the email', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    $user = User::factory()->create(['email' => 'nhale@example.org']);
    $this->mock(Google2FA::class)->shouldReceive('getCurrentOtp')->with($user->totp_secret)->andReturn('123456');
    // 1790000017 is 7 seconds into its thirty, and not 7 into a span of 29 or 31.
    $this->travelTo(Carbon::createFromTimestamp(1790000017));

    expect(cmdRun('rollcall:totp-code', ['email' => 'NHale@Example.org']))->toBe([0, ['123456', 'Good for about 23 more seconds.']]);
});
