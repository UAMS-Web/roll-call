<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class UserCreate extends Command
{
    protected $signature = 'rollcall:user-create
        {email}
        {name}
        {--role=auditor : operator, reviewer, or auditor}
        {--password= : Leave empty to generate one}';

    protected $description = 'Create a hub user with an authenticator (TOTP) secret';

    public function handle(Google2FA $google2fa): int
    {
        $role = (string) $this->option('role');
        if (! in_array($role, (array) config('rollcall.roles'), true)) {
            $this->error('Role must be one of: '.implode(', ', (array) config('rollcall.roles')));

            return self::FAILURE;
        }

        $email = strtolower((string) $this->argument('email'));
        if (User::query()->where('email', $email)->exists()) {
            $this->error('A user with that email already exists.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: Str::password(20, symbols: false));
        $secret = $google2fa->generateSecretKey(32);

        User::create([
            'email' => $email,
            'name' => (string) $this->argument('name'),
            'password' => $password,
            'role' => $role,
            'totp_secret' => $secret,
            'totp_confirmed_at' => now(),
        ]);

        $this->info("Created {$role} {$email}.");
        if (! $this->option('password')) {
            $this->line("Password: {$password}");
        }

        $this->line("Authenticator secret: {$secret}");
        $this->line('otpauth URI: '.$google2fa->getQRCodeUrl('Roll Call', $email, $secret));

        return self::SUCCESS;
    }
}
