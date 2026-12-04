<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Install;
use Illuminate\Console\Command;

class InstallDisable extends Command
{
    protected $signature = 'rollcall:install-disable {install : The install ID (key prefix)} {--enable : Turn it back on instead}';

    protected $description = 'Stop (or resume) accepting data from one install. Stored events are kept.';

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

        // Only the truth of the value is read, which the cast does not change.
        // @pest-mutate-ignore: RemoveBooleanCast
        $enable = (bool) $this->option('enable');
        $install->forceFill(['disabled_at' => $enable ? null : now()])->save();

        $this->info($enable
            ? "{$install->name} is accepted again. Its agent resumes with its next run."
            : "{$install->name} is disabled. The hub now refuses its requests (401); events already stored stay until retention removes them.");

        return self::SUCCESS;
    }
}
