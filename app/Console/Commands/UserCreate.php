<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Value;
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
        $rawRole = $this->option('role');
        // Any default that is not a role is refused with the same message.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $role = is_string($rawRole) ? $rawRole : '';
        if (! in_array($role, (array) config('rollcall.roles'), true)) {
            $this->error('Role must be one of: '.implode(', ', Value::strings(config('rollcall.roles'))));

            return self::FAILURE;
        }

        $rawEmail = $this->argument('email');
        $email = strtolower(is_string($rawEmail) ? $rawEmail : '');
        if (User::query()->where('email', $email)->exists()) {
            $this->error('A user with that email already exists.');

            return self::FAILURE;
        }

        $rawPassword = $this->option('password');
        $password = is_string($rawPassword) && $rawPassword !== '' ? $rawPassword : Str::password(20, symbols: false);
        $secret = $google2fa->generateSecretKey(32);
        $rawName = $this->argument('name');

        User::create([
            'email' => $email,
            'name' => is_string($rawName) ? $rawName : '',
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
