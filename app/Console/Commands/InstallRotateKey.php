<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Install;
use Illuminate\Console\Command;

class InstallRotateKey extends Command
{
    protected $signature = 'rollcall:install-rotate-key {install : The install ID (key prefix)}';

    protected $description = 'Issue a new key for an install. The old key stops working at once.';

    public function handle(): int
    {
        $rawInstall = $this->argument('install');
        // Every install the app creates has a ULID for its public ID, so either default finds nothing.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $publicId = is_string($rawInstall) ? $rawInstall : '';
        $install = Install::query()->where('public_id', $publicId)->first();

        if ($install === null) {
            $this->error('No install with that ID.');

            return self::FAILURE;
        }

        $key = $install->rotateKey();
        $this->info("New key for {$install->name}. Replace ROLLCALL_INSTALL_KEY in wp-config.php:");
        $this->line("define( 'ROLLCALL_INSTALL_KEY', '{$key}' );");

        return self::SUCCESS;
    }
}
