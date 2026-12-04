<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use PragmaRX\Google2FA\Google2FA;

class UserTotp extends Command
{
    protected $signature = 'rollcall:user-totp {email}';

    protected $description = 'Issue a new authenticator (TOTP) secret for a hub user';

    public function handle(Google2FA $google2fa): int
    {
        $rawEmail = $this->argument('email');
        // No user has an empty email or the mutated one, so either default finds nobody.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $email = is_string($rawEmail) ? $rawEmail : '';
        $user = User::query()->where('email', strtolower($email))->first();

        if ($user === null) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $secret = $google2fa->generateSecretKey(32);
        $user->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => now()])->save();

        $this->info("New authenticator secret for {$user->email}. The old one no longer works.");
        $this->line("Authenticator secret: {$secret}");
        $this->line('otpauth URI: '.$google2fa->getQRCodeUrl('Roll Call', $user->email, $secret));

        return self::SUCCESS;
    }
}
