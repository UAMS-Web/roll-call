<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class DatabaseSeeder extends Seeder
{
    /**
     * Demo hub users (one per role) and the demo estate. Local and testing only.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Refusing to seed demo data in production.');

            return;
        }

        $google2fa = new Google2FA;
        foreach (['operator', 'reviewer', 'auditor'] as $role) {
            $email = "{$role}@example.org";
            if (User::query()->where('email', $email)->exists()) {
                continue;
            }

            $password = Str::password(16, symbols: false);
            $secret = $google2fa->generateSecretKey(32);
            User::create([
                'name' => 'Demo '.ucfirst($role),
                'email' => $email,
                'password' => $password,
                'role' => $role,
                'totp_secret' => $secret,
                'totp_confirmed_at' => now(),
            ]);
            $this->command?->line("{$role}: {$email}  password {$password}  authenticator secret {$secret}");
        }

        $this->call(DemoEstateSeeder::class);
    }
}
