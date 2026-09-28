<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Identity;
use App\Models\Install;

/**
 * Finds or creates the account for a WordPress user on an install, and links it to an identity
 * by email hash. Manual merge and split arrive in build step 4.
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
            $changes['identity_id'] = $this->identityFor($emailHash, $userLogin)->id;
        } elseif ($account->identity_id === null && $emailHash === null && $account->email_hash === null) {
            // No hash yet: give the account its own identity so the dashboard still groups by person.
            $changes['identity_id'] = Identity::create(['display_name' => $userLogin])->id;
        }

        if ($changes !== []) {
            $account->forceFill($changes)->save();
        }

        return $account;
    }

    private function identityFor(string $emailHash, ?string $userLogin): Identity
    {
        return Identity::firstOrCreate(['email_hash' => $emailHash], ['display_name' => $userLogin]);
    }
}
