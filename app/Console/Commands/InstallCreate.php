<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Install;
use App\Support\Value;
use Illuminate\Console\Command;

class InstallCreate extends Command
{
    protected $signature = 'rollcall:install-create
        {name : Display name for the install}
        {url : The install\'s main URL}
        {--environment=production : production, staging, or development}';

    protected $description = 'Register a WordPress install and print its key (shown once)';

    public function handle(): int
    {
        $rawEnv = $this->option('environment');
        // Any default that is not an environment is refused with the same message.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $env = is_string($rawEnv) ? $rawEnv : '';
        if (! in_array($env, ['production', 'staging', 'development'], true)) {
            $this->error('Environment must be production, staging, or development.');

            return self::FAILURE;
        }

        $rawName = $this->argument('name');
        $rawUrl = $this->argument('url');

        [$install, $key] = Install::register([
            'name' => is_string($rawName) ? $rawName : '',
            'url' => rtrim(is_string($rawUrl) ? $rawUrl : '', '/'),
            'environment' => $env,
        ]);

        $this->info("Registered install {$install->public_id} ({$install->name}).");
        $this->line("Add these to that site's wp-config.php. The key is not shown again.");
        $this->newLine();
        $this->line("define( 'ROLLCALL_HUB_URL', '".rtrim(Value::string(config('app.url')), '/')."' );");
        $this->line("define( 'ROLLCALL_INSTALL_KEY', '{$key}' );");

        return self::SUCCESS;
    }
}
