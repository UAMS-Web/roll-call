<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use PragmaRX\Google2FA\Google2FA;

/**
 * Local development convenience: prints the current authenticator code for a hub user.
 * Refuses to run outside the local environment.
 */
class TotpCode extends Command
{
    protected $signature = 'rollcall:totp-code {email}';

    protected $description = 'Print the current six-digit sign-in code for a hub user (local environment only)';

    public function handle(Google2FA $google2fa): int
    {
        if (! app()->environment('local')) {
            $this->error('This command only runs when APP_ENV=local.');

            return self::FAILURE;
        }

        $rawEmail = $this->argument('email');
        // No user has an empty email or the mutated one, so either default finds nobody.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $email = is_string($rawEmail) ? $rawEmail : '';
        $user = User::query()->where('email', strtolower($email))->first();

        if ($user === null || $user->totp_secret === null) {
            $this->error('No user with an authenticator for that email.');

            return self::FAILURE;
        }

        $remaining = 30 - (now()->getTimestamp() % 30);
        $this->line($google2fa->getCurrentOtp($user->totp_secret));
        $this->line("Good for about {$remaining} more seconds.");

        return self::SUCCESS;
    }
}
