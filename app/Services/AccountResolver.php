<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Identity;
use App\Models\IdentityEmailHash;
use App\Models\Install;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Finds or creates the account for a WordPress user on an install and links it to an identity
 * through the first email hash it reports. A later change of address neither moves the account nor
 * claims the new address for its person, because nothing shows the user owns it. An account an
 * operator moved by hand (identity_locked) keeps its identity.
 *
 * Batches can be processed out of order, so a login or email hash older than what the account
 * already says changes neither it nor the identity.
 */
class AccountResolver
{
    /** @var array<string, Account> */
    private array $cache = [];

    /**
     * The caller saves the account afterwards, which records the times.
     *
     * @param  Carbon  $asOf  when the login and email hash were true
     */
    public function resolve(Install $install, int $wpUserId, ?string $userLogin, ?string $emailHash, Carbon $asOf): Account
    {
        $key = $install->id.':'.$wpUserId;
        $account = $this->cache[$key] ??= Account::firstOrCreate(
            ['install_id' => $install->id, 'wp_user_id' => $wpUserId],
            ['first_seen_at' => now()],
        );

        $changes = [];
        if ($userLogin !== null && $userLogin !== '' && ! $account->user_login_as_of?->gt($asOf)) {
            // The time moves even when the value does not: it is what refuses an older one.
            $changes['user_login_as_of'] = $asOf;
            if ($account->user_login !== $userLogin) {
                $changes['user_login'] = $userLogin;
            }
        }

        $currentHash = $emailHash !== null && ! $account->email_hash_as_of?->gt($asOf);
        if ($currentHash) {
            $changes['email_hash_as_of'] = $asOf;
        }

        if ($currentHash && $account->email_hash !== $emailHash) {
            $changes['email_hash'] = $emailHash;
            $first = $account->email_hash === null;
            if ($first) {
                $changes['linked_email_hash'] = $emailHash;
            }

            if ($account->identity_id === null || ($first && ! $account->identity_locked)) {
                $changes['identity_id'] = $this->identityFor($emailHash, $userLogin)->id;
            } elseif ($first) {
                $this->claimHash($account->identity_id, $emailHash);
            }
        } elseif ($account->identity_id === null) {
            // No hash yet: the account gets its own identity so the dashboard still groups by person.
            $changes['identity_id'] = Identity::create(['display_name' => $userLogin])->id;
        }

        $account->forceFill($changes);
        // The times alone wait for the caller's save: a batch saves each account once.
        if (array_diff(array_keys($changes), ['user_login_as_of', 'email_hash_as_of']) !== []) {
            $account->save();
        }

        return $account;
    }

    public function identityFor(string $emailHash, ?string $displayName): Identity
    {
        $alias = IdentityEmailHash::query()->with('identity')->where('email_hash', $emailHash)->first();
        if ($alias !== null && $alias->identity !== null) {
            return $alias->identity;
        }

        $identity = Identity::create(['display_name' => $displayName]);

        try {
            IdentityEmailHash::create(['identity_id' => $identity->id, 'email_hash' => $emailHash]);
        } catch (UniqueConstraintViolationException) {
            // Another worker linked this hash first; use its identity.
            $identity->delete();

            $existing = IdentityEmailHash::query()->where('email_hash', $emailHash)->firstOrFail()->identity;
            if ($existing === null) {
                throw new \RuntimeException('Existing email hash has no linked identity.');
            }

            return $existing;
        }

        return $identity;
    }

    /**
     * Point an unclaimed hash at an identity, so later accounts with that hash join it.
     */
    private function claimHash(int $identityId, string $emailHash): void
    {
        IdentityEmailHash::query()->firstOrCreate(['email_hash' => $emailHash], ['identity_id' => $identityId]);
    }
}
