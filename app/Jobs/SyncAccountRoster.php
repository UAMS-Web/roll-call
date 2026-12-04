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
        $takenAt = Carbon::parse($payload['roster']['taken_at'])->utc();

        DB::transaction(function () use ($batch, $install, $payload, $rosterId, $takenAt, $accounts): void {
            // Serializes pages of one install so exactly one of them sees the roster complete.
            Install::query()->whereKey($install->id)->lockForUpdate()->first();

            foreach ($payload['accounts'] as $row) {
                $account = $accounts->resolve($install, Value::int($row['user_id']), $row['user_login'] ?? null, $row['user_email_hash'] ?? null);
                $this->apply($account, $row, $rosterId, $takenAt);
            }

            $batch->forceFill(['status' => 'processed', 'processed_at' => now(), 'payload' => null])->save();

            $this->finishIfComplete($install->refresh(), $rosterId, Value::int($payload['roster']['pages']), $takenAt);
        });
    }

    public function failed(Throwable $e): void
    {
        // Only the exception class and SQL state: a database error message can quote event values.
        // The payload stays so the batch can be re-run after a fix; retention clears it after 30 days.
        Batch::query()->whereKey($this->batchId)->update([
            'status' => 'failed',
            'error' => $e::class.($e instanceof QueryException ? ' (SQLSTATE '.$e->getCode().')' : ''),
        ]);
    }

    /**
     * @param  AccountRow  $row
     */
    private function apply(Account $account, array $row, string $rosterId, Carbon $takenAt): void
    {
        $lastLogin = isset($row['last_login_at']) ? Carbon::parse($row['last_login_at'])->utc() : null;
        $roles = [];
        // Validation admits only an array or null.
        // @pest-mutate-ignore: RemoveArrayCast
        $given = (array) ($row['roles_by_blog'] ?? []);
        foreach ($given as $blogId => $list) {
            // The jsonb column stores the key the same, and orders the keys itself.
            // @pest-mutate-ignore: RemoveIntegerCast
            $roles[(int) $blogId] = array_values(Value::strings((array) $list));
        }

        // As above.
        // @pest-mutate-ignore: RemoveFunctionCall
        ksort($roles);

        $changes = [
            'display_name' => $row['display_name'] ?? null,
            'registered_at' => isset($row['registered_at']) ? Carbon::parse($row['registered_at'])->utc() : null,
            'roles_by_blog' => $roles,
            // The model casts the column to a boolean.
            // @pest-mutate-ignore: RemoveBooleanCast
            'is_super_admin' => (bool) ($row['is_super_admin'] ?? false),
            'unfiltered_html_blogs' => array_values(array_map(
                Value::int(...),
                // Validation admits only an array or null.
                // @pest-mutate-ignore: RemoveArrayCast
                (array) ($row['unfiltered_html_blogs'] ?? []),
            )),
            'app_password_count' => Value::int(data_get($row, 'app_passwords.count', 0)),
            'app_password_last_used_at' => data_get($row, 'app_passwords.last_used_at') !== null ? Carbon::parse(Value::string(data_get($row, 'app_passwords.last_used_at')))->utc() : null,
            'last_roster_id' => $rosterId,
            'roster_seen_at' => $takenAt,
            'deleted_in_wp_at' => null,
        ];
        if ($lastLogin instanceof Carbon && ($account->last_login_at === null || $account->last_login_at->lt($lastLogin))) {
            $changes['last_login_at'] = $lastLogin;
        }

        $account->forceFill($changes)->save();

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
            // Accounts the hub first saw after the snapshot was taken are too new to judge.
            ->where('first_seen_at', '<', $takenAt->format('Y-m-d H:i:s.u'))
            ->where(fn ($q) => $q->whereNull('last_roster_id')->orWhere('last_roster_id', '!=', $rosterId))
            ->update(['deleted_in_wp_at' => $takenAt]);

        $install->forceFill(['last_roster_id' => $rosterId, 'last_roster_at' => $takenAt])->save();
    }
}
