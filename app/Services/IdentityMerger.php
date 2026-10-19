<?php

namespace App\Services;

use App\Models\Account;
use App\Models\DashboardAudit;
use App\Models\Identity;
use App\Models\IdentityEmailHash;
use App\Models\Signal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manual merge and split of people. Events never change: they point at accounts, and only the
 * accounts' identity_id moves. Every merge and split is written to dashboard_audit.
 */
class IdentityMerger
{
    /**
     * Move every account, email hash, and note of $from into $into, then remove $from.
     */
    public function merge(Identity $into, Identity $from, User $by): Identity
    {
        if ($into->is($from)) {
            throw new InvalidArgumentException('Cannot merge a person into themselves.');
        }

        return DB::transaction(function () use ($into, $from, $by) {
            $accounts = Account::query()->where('identity_id', $from->id)->pluck('id')->all();

            Account::query()->where('identity_id', $from->id)->update(['identity_id' => $into->id, 'identity_locked' => true]);
            IdentityEmailHash::query()->where('identity_id', $from->id)->update(['identity_id' => $into->id]);
            DB::table('identity_notes')->where('identity_id', $from->id)->update(['identity_id' => $into->id]);
            // Signals move too; a finding already on the kept person wins over its duplicate.
            foreach (Signal::query()->where('identity_id', $from->id)->get() as $signal) {
                $signal->forceFill(['identity_id' => $into->id])->save();
            }

            if ($from->is_web_services && ! $into->is_web_services) {
                $into->forceFill(['is_web_services' => true])->save();
            }

            if ($into->display_name === null && $from->display_name !== null) {
                $into->forceFill(['display_name' => $from->display_name])->save();
            }

            DashboardAudit::record('identity_merge', 'identity:'.$into->id, [
                'merged_identity' => $from->id,
                'merged_name' => $from->display_name,
                'accounts' => $accounts,
            ], $by->id);

            $from->delete();

            return $into->refresh();
        });
    }

    /**
     * Move one account out to a new person. The account's email hash goes with it when no other
     * account of the old person shares that hash.
     */
    public function split(Account $account, User $by): Identity
    {
        $old = $account->identity;
        if ($old === null) {
            throw new InvalidArgumentException('The account has no person to split from.');
        }

        if ($old->accounts()->count() < 2) {
            throw new InvalidArgumentException('The account is the only one this person has.');
        }

        return DB::transaction(function () use ($account, $old, $by) {
            $new = Identity::create(['display_name' => $account->display_name ?: $account->user_login]);

            $account->forceFill(['identity_id' => $new->id, 'identity_locked' => true])->save();

            if ($account->email_hash !== null) {
                $shared = Account::query()
                    ->where('identity_id', $old->id)
                    ->where('email_hash', $account->email_hash)
                    ->exists();
                if (! $shared) {
                    IdentityEmailHash::query()->where('email_hash', $account->email_hash)->update(['identity_id' => $new->id]);
                }
            }

            DashboardAudit::record('identity_split', 'identity:'.$old->id, [
                'account' => $account->id,
                'new_identity' => $new->id,
            ], $by->id);

            return $new;
        });
    }
}
