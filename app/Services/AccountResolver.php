<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Identity;
use App\Models\IdentityEmailHash;
use App\Models\Install;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Finds or creates the account for a WordPress user on an install and links it to an identity
 * through its email hash. An account an operator moved by hand (identity_locked) keeps its identity.
 */
class AccountResolver
{
    /** @var array<string, Account> */
    private array $cache = [];

    public function resolve(Install $install, int $wpUserId, ?string $userLogin, ?string $emailHash): Account
    {
        $key = $install->id.':'.$wpUserId;
        $account = $this->cache[$key] ??= Account::firstOrCreate(
            ['install_id' => $install->id, 'wp_user_id' => $wpUserId],
            ['first_seen_at' => now()],
        );

        $changes = [];
        if ($userLogin !== null && $userLogin !== '' && $account->user_login !== $userLogin) {
            $changes['user_login'] = $userLogin;
        }

        if ($emailHash !== null && $account->email_hash !== $emailHash) {
            $changes['email_hash'] = $emailHash;
            if ($account->identity_locked && $account->identity_id !== null) {
                $this->claimHash($account->identity_id, $emailHash);
            } else {
                $changes['identity_id'] = $this->identityFor($emailHash, $userLogin)->id;
            }
        } elseif ($account->identity_id === null) {
            // No hash yet: the account gets its own identity so the dashboard still groups by person.
            $changes['identity_id'] = Identity::create(['display_name' => $userLogin])->id;
        }

        if ($changes !== []) {
            $account->forceFill($changes)->save();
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
