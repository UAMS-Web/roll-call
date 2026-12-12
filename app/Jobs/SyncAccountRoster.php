<?php

namespace App\Jobs;

use App\Ingest\Rules;
use App\Models\Account;
use App\Models\Batch;
use App\Models\Identity;
use App\Models\Install;
use App\Services\AccountResolver;
use App\Support\Value;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies one page of an account roster. When every page of a roster has been processed, accounts
 * the roster did not list are marked deleted in WordPress.
 *
 * A roster processed after a newer one leaves what the newer one covered as it was. It may still
 * move a last login later, and add an account the hub did not have.
 *
 * @phpstan-import-type AccountRow from Rules
 * @phpstan-import-type AccountsBody from Rules
 */
class SyncAccountRoster implements ShouldQueue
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

    public function handle(AccountResolver $accounts): void
    {
        $batch = Batch::query()->with('install')->find($this->batchId);

        if ($batch === null || $batch->status === 'processed' || $batch->payload === null) {
            return;
        }

        $install = $batch->install;
        /** @var AccountsBody $payload Validated by Rules::accounts() before it was stored. */
        $payload = $batch->payload;
        $rosterId = strtolower(Value::string($payload['roster']['id']));
        // No roster was taken after it arrived. Left as sent, one from an agent whose clock runs
        // ahead would pass for newer than every roster that follows it.
        $takenAt = Carbon::parse($payload['roster']['taken_at'])->utc()->min($batch->received_at->copy()->endOfSecond());

        DB::transaction(function () use ($batch, $install, $payload, $rosterId, $takenAt, $accounts): void {
            // Serializes pages of one install so exactly one of them sees the roster complete.
            // Not a plain "for update": that also blocks the key check of every row inserted for this
            // install, and event ingest holds account rows while it inserts.
            $locked = Install::query()->whereKey($install->id)->lock('for no key update')->sole();

            // The batch may be on the queue twice, and the other run may have finished while this one waited.
            if (Batch::query()->unprocessed()->whereKey($batch->id)->doesntExist()) {
                return;
            }

            // When a newer roster has already been seen through to the end, the time it was taken.
            $newer = $locked->last_roster_id !== $rosterId && $locked->last_roster_at?->gte($takenAt) ? $locked->last_roster_at : null;

            foreach ($payload['accounts'] as $row) {
                $userId = Value::int($row['user_id']);
                $known = Account::query()->where('install_id', $install->id)->where('wp_user_id', $userId)->first();

                // Resolving writes the login and the identity, so this comes first.
                if ($known !== null && $this->supersedes($known, $takenAt, $newer)) {
                    $this->keepLaterLogin($known, $row, $takenAt);

                    continue;
                }

                $account = $accounts->resolve($install, $userId, $row['user_login'] ?? null, $row['user_email_hash'] ?? null, $takenAt);
                $this->apply($account, $row, $rosterId, $takenAt);

                // The newer roster did not list an account the hub is only now hearing of.
                // With no newer roster the time is null, which the account already holds, so nothing is written.
                if ($known === null) {
                    $account->forceFill(['deleted_in_wp_at' => $newer])->save();
                }
            }

            $batch->forceFill(['status' => 'processed', 'processed_at' => now(), 'payload' => null, 'error' => null])->save();

            $this->finishIfComplete($install->refresh(), $rosterId, Value::int($payload['roster']['pages']), $takenAt);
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
     * Whether something newer than this roster already says how the account stands: a roster that
     * listed it, a deletion, or a complete roster that judged it.
     */
    private function supersedes(Account $account, Carbon $takenAt, ?Carbon $newer): bool
    {
        return $account->roster_seen_at?->gt($takenAt)
            || $account->deleted_in_wp_at?->gt($takenAt)
            || ($newer instanceof Carbon && $account->first_seen_at?->lt($newer));
    }

    /**
     * @param  AccountRow  $row
     * @param  Carbon  $takenAt  No login in the roster happened after it was taken; a later one is stored at this time.
     */
    private function keepLaterLogin(Account $account, array $row, Carbon $takenAt): void
    {
        $lastLogin = isset($row['last_login_at']) ? Carbon::parse($row['last_login_at'])->utc()->min($takenAt)->copy() : null;

        if ($lastLogin instanceof Carbon && ($account->last_login_at === null || $account->last_login_at->lt($lastLogin))) {
            $account->forceFill(['last_login_at' => $lastLogin])->save();
        }
    }

    /**
     * @param  AccountRow  $row
     */
    private function apply(Account $account, array $row, string $rosterId, Carbon $takenAt): void
    {
        $roles = [];
        foreach ((array) ($row['roles_by_blog'] ?? []) as $blogId => $list) {
            $roles[(int) $blogId] = array_values(Value::strings((array) $list));
        }

        $changes = [
            'display_name' => $row['display_name'] ?? null,
            // Like the last login, neither of these can be later than the roster that reports it.
            'registered_at' => isset($row['registered_at']) ? Carbon::parse($row['registered_at'])->utc()->min($takenAt)->copy() : null,
            'unfiltered_html_blogs' => array_values(array_map(Value::int(...), (array) ($row['unfiltered_html_blogs'] ?? []))),
            'app_password_count' => Value::int(data_get($row, 'app_passwords.count', 0)),
            'app_password_last_used_at' => data_get($row, 'app_passwords.last_used_at') !== null ? Carbon::parse(Value::string(data_get($row, 'app_passwords.last_used_at')))->utc()->min($takenAt)->copy() : null,
            'last_roster_id' => $rosterId,
            'roster_seen_at' => $takenAt,
            'deleted_in_wp_at' => null,
        ] + $account->snapshotOfRoles(
            $roles,
            // The model casts the column to a boolean.
            // @pest-mutate-ignore: RemoveBooleanCast
            (bool) ($row['is_super_admin'] ?? false),
            $takenAt,
        );
        $account->forceFill($changes)->save();
        $this->keepLaterLogin($account, $row, $takenAt);

        // A person still named after a login gets the real display name the first time one arrives.
        $name = $row['display_name'] ?? null;
        if (is_string($name) && $name !== '' && $account->identity_id !== null) {
            $identity = Identity::query()->find($account->identity_id);
            // Only when every account of this person is on this install: one install must not be able
            // to rename someone whose other accounts live elsewhere.
            $elsewhere = $identity !== null && Account::query()->where('identity_id', $identity->id)->where('install_id', '!=', $account->install_id)->exists();
            if ($identity !== null && ! $elsewhere && ($identity->display_name === null || $identity->display_name === $account->user_login)) {
                $identity->forceFill(['display_name' => $name])->save();
            }
        }
    }

    private function finishIfComplete(Install $install, string $rosterId, int $pages, Carbon $takenAt): void
    {
        $processed = Batch::query()
            ->where('install_id', $install->id)
            ->where('roster_id', $rosterId)
            ->where('status', 'processed')
            ->distinct()
            ->count('roster_page');

        if ($processed < $pages) {
            return;
        }

        // An older roster finishing late must not undo what a newer one found.
        if ($install->last_roster_at !== null && $install->last_roster_at->gte($takenAt) && $install->last_roster_id !== $rosterId) {
            return;
        }

        Account::query()
            ->where('install_id', $install->id)
            ->whereNull('deleted_in_wp_at')
            // Accounts the hub first saw after the snapshot was taken are too new to judge, unless an
            // older roster listed them: those existed before it.
            ->where(fn ($q) => $q->where('first_seen_at', '<', $takenAt->format('Y-m-d H:i:s.u'))->orWhere('roster_seen_at', '<', $takenAt->format('Y-m-d H:i:s.u')))
            ->where(fn ($q) => $q->whereNull('last_roster_id')->orWhere('last_roster_id', '!=', $rosterId))
            // Nor is one a newer roster has listed, though its other pages are still to come.
            ->where(fn ($q) => $q->whereNull('roster_seen_at')->orWhere('roster_seen_at', '<=', $takenAt->format('Y-m-d H:i:s.u')))
            ->update(['deleted_in_wp_at' => $takenAt]);

        $install->forceFill(['last_roster_id' => $rosterId, 'last_roster_at' => $takenAt])->save();
    }
}
