<?php

namespace App\Jobs;

use App\Ingest\Rules;
use App\Models\Account;
use App\Models\ActivitySample;
use App\Models\Batch;
use App\Models\Event;
use App\Models\Install;
use App\Models\Session;
use App\Services\AccountResolver;
use App\Services\IpClassifier;
use App\Services\UserAgentParser;
use App\Support\Value;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Diffs a session census against the open sessions the hub already knows for the install.
 * New token hashes open sessions; missing ones close them; the rest get their last_seen updated.
 * A census processed after a newer one still opens and refreshes sessions, but leaves the account
 * and the account a session belongs to as they were.
 *
 * @phpstan-import-type SessionsBody from Rules
 */
class DiffSessionCensus implements ShouldQueue
{
    use Queueable;

    // A property default has no line the coverage driver records; JobsTest asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [
        // As above.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
        10,
        // As above.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
        60,
        // As above.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
        300,
    ];

    public function __construct(public string $batchId) {}

    public function handle(IpClassifier $ips, UserAgentParser $uas, AccountResolver $accounts): void
    {
        $batch = Batch::query()->with('install')->find($this->batchId);

        if ($batch === null || $batch->status === 'processed' || $batch->payload === null) {
            return;
        }

        $install = $batch->install;
        /** @var SessionsBody $payload Validated by Rules::sessions() before it was stored. */
        $payload = $batch->payload;
        // No census was taken after it arrived. Left as sent, one from an agent whose clock runs
        // ahead would pass for newer than every census that follows it.
        $takenAt = Carbon::parse($payload['census']['taken_at'])->utc()->min($batch->received_at->copy()->endOfSecond());
        // It is only tested for truth, which every value validation admits answers the same way.
        // @pest-mutate-ignore: RemoveBooleanCast
        $complete = (bool) $payload['census']['complete'];
        $activeCutoff = $takenAt->copy()->subMinutes(Value::int(config('rollcall.active_minutes')));

        DB::transaction(function () use ($batch, $install, $payload, $takenAt, $complete, $activeCutoff, $ips, $uas, $accounts): void {
            // Serializes the censuses of one install, so two cannot both count as the newest.
            // Not a plain "for update": that also blocks the key check of every row inserted for this
            // install, and event ingest holds account rows while it inserts.
            Install::query()->whereKey($install->id)->lock('for no key update')->first();

            // The batch may be on the queue twice, and the other run may have finished while this one waited.
            if (Batch::query()->unprocessed()->whereKey($batch->id)->doesntExist()) {
                return;
            }

            // A census older than one already applied may add or refresh sessions but never closes any.
            $latest = ActivitySample::query()->where('install_id', $install->id)->max('sampled_at');
            $isLatest = $latest === null || $takenAt->gt(Carbon::parse(Value::string($latest)));

            $seen = [];
            $activeUsers = [];

            foreach ($payload['sessions'] as $s) {
                $userId = Value::int($s['user_id']);
                $known = Account::query()->where('install_id', $install->id)->where('wp_user_id', $userId)->first();
                // A newer census, or a newer roster that listed the account, already says how it stands.
                $superseded = $known !== null && (! $isLatest || $known->roster_seen_at?->gt($takenAt));
                $account = $superseded ? $known : $accounts->resolve($install, $userId, $s['user_login'] ?? null, $s['user_email_hash'] ?? null, $takenAt);
                // Seen and signed in no later than the census was taken; a session's expiry may be ahead.
                $lastSeen = isset($s['last_seen_at']) ? Carbon::parse($s['last_seen_at'])->utc()->min($takenAt)->copy() : null;

                $accountChanges = $superseded ? [] : $account->snapshotOfRoles(
                    $this->normalizeRoles($s['roles_by_blog'] ?? []),
                    // The model casts the column to a boolean.
                    // @pest-mutate-ignore: RemoveBooleanCast
                    (bool) ($s['is_super_admin'] ?? false),
                    $takenAt,
                );
                if ($lastSeen instanceof Carbon && ($account->last_seen_at === null || $account->last_seen_at->lt($lastSeen))) {
                    $accountChanges['last_seen_at'] = $lastSeen;
                }

                $account->forceFill($accountChanges)->save();

                if ($lastSeen instanceof Carbon && $lastSeen->gte($activeCutoff)) {
                    // Only the keys are counted.
                    // @pest-mutate-ignore: TrueToFalse
                    $activeUsers[$account->id] = true;
                }

                $tokenHash = Value::string($s['token_hash']);
                $seen[] = $tokenHash;

                $session = Session::query()
                    ->where('install_id', $install->id)
                    ->where('token_hash', $tokenHash)
                    ->first();

                if ($session === null) {
                    $ip = $s['ip'] ?? null;
                    $ua = $s['user_agent'] ?? null;
                    $parsed = $uas->parse($ua);

                    Session::create([
                        'install_id' => $install->id,
                        'account_id' => $account->id,
                        'token_hash' => $tokenHash,
                        'user_login' => $s['user_login'] ?? null,
                        'ip' => $ip,
                        'user_agent' => $ua,
                        'ua_family' => $parsed['family'],
                        'ua_os' => $parsed['os'],
                        'login_at' => isset($s['login_at']) ? Carbon::parse($s['login_at'])->utc()->min($takenAt)->copy() : null,
                        'expires_at' => isset($s['expires_at']) ? Carbon::parse($s['expires_at'])->utc() : null,
                        'first_seen_at' => $takenAt,
                        'last_seen_at' => $lastSeen,
                        'last_census_at' => $takenAt,
                        'login_event_id' => $this->loginEventId($install, $tokenHash),
                    ] + $ips->describe($ip));

                    continue;
                }

                $update = $isLatest ? ['account_id' => $account->id] : [];
                if ($takenAt->gt($session->last_census_at)) {
                    $update['last_census_at'] = $takenAt;
                }

                if ($lastSeen instanceof Carbon && ($session->last_seen_at === null || $session->last_seen_at->lt($lastSeen))) {
                    $update['last_seen_at'] = $lastSeen;
                }

                if ($session->ended_at !== null && $isLatest) {
                    // WordPress still has the token, so the session never really ended.
                    $update['ended_at'] = null;
                    $update['end_reason'] = null;
                }

                $session->forceFill($update)->save();
            }

            if ($complete && $isLatest) {
                $this->closeMissing($install, $seen, $takenAt);
            }

            if ($isLatest) {
                ActivitySample::create([
                    'install_id' => $install->id,
                    'sampled_at' => $takenAt,
                    'open_sessions' => count($seen),
                    'active_5m' => count($activeUsers),
                ]);
            }

            $batch->forceFill(['status' => 'processed', 'processed_at' => now(), 'payload' => null, 'error' => null])->save();
        });
    }

    public function failed(Throwable $e): void
    {
        // Only the exception class and SQL state: a database error message can quote event values.
        // The payload stays so the batch can be run again, by RequeueBatches; retention clears it after 30 days.
        // One that another run has finished is left alone.
        Batch::query()->unprocessed()->whereKey($this->batchId)->update([
            'status' => 'failed',
            'error' => $e::class.($e instanceof QueryException ? ' (SQLSTATE '.$e->getCode().')' : ''),
        ]);
    }

    /**
     * @param  list<string>  $seen
     */
    private function closeMissing(Install $install, array $seen, Carbon $takenAt): void
    {
        $gone = Session::query()
            ->where('install_id', $install->id)
            ->whereNull('ended_at')
            ->when($seen !== [], fn ($q) => $q->whereNotIn('token_hash', $seen))
            ->get();

        foreach ($gone as $session) {
            $session->forceFill([
                'ended_at' => $takenAt,
                'end_reason' => $this->endReason($install, $session, $takenAt),
            ])->save();
        }
    }

    private function endReason(Install $install, Session $session, Carbon $takenAt): string
    {
        $loggedOut = Event::query()
            ->where('install_id', $install->id)
            ->where('event', 'logout')
            ->where('meta->session', $session->token_hash)
            ->exists();

        if ($loggedOut) {
            return 'logout';
        }

        if ($session->expires_at !== null && $session->expires_at->lte($takenAt)) {
            return 'expired';
        }

        return 'destroyed';
    }

    private function loginEventId(Install $install, string $tokenHash): ?int
    {
        $id = Event::query()
            ->where('install_id', $install->id)
            ->where('event', 'login.success')
            ->where('meta->session', $tokenHash)
            ->value('id');

        return $id === null ? null : Value::int($id);
    }

    /**
     * @param  array<int|string, mixed>  $roles
     * @return array<int, list<string>>
     */
    private function normalizeRoles(array $roles): array
    {
        $out = [];
        foreach ($roles as $blogId => $list) {
            $out[(int) $blogId] = array_values(Value::strings((array) $list));
        }

        return $out;
    }
}
