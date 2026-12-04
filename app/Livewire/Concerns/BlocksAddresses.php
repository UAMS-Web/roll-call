<?php

namespace App\Livewire\Concerns;

use App\Services\Blocklist;
use Illuminate\Support\Facades\Gate;

/**
 * One-click "Block for 7 days" used on Failed logins and on failed-login burst alerts.
 */
trait BlocksAddresses
{
    public ?string $blockMessage = null;

    protected function blockAddress(?string $ip, string $reason): void
    {
        Gate::authorize('manage-blocklist');

        if ($ip === null || $ip === '') {
            $this->blockMessage = 'The raw address is no longer stored (older than 30 days), so it cannot be blocked from here.';

            return;
        }

        $blocklist = app(Blocklist::class);
        if ($refusal = $blocklist->refusal($ip)) {
            $this->blockMessage = $refusal;

            return;
        }

        $user = auth()->user();
        abort_if($user === null, 403);

        $blocklist->add(
            $ip,
            // add() makes seven days of any length it does not offer, the mutated ones included.
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            7,
            $reason,
            $user,
        );
        $this->blockMessage = "Blocked {$ip} for 7 days on every install. Agents pick it up within 5 minutes. Manage it on the Block list page.";
    }
}
