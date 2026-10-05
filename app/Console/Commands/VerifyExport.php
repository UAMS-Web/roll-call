<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ExportSigner;
use Illuminate\Console\Command;

class VerifyExport extends Command
{
    protected $signature = 'rollcall:verify-export {manifest : The manifest text printed at the end of the PDF summary} {signature : The signature printed under it}';

    protected $description = 'Check that an export summary was produced by this hub and not changed';

    public function handle(): int
    {
        if (ExportSigner::verify((string) $this->argument('manifest'), (string) $this->argument('signature'))) {
            $this->info('Valid: this hub produced this manifest, and it has not been changed.');

            return self::SUCCESS;
        }

        $this->error('Not valid: the manifest was changed, was produced elsewhere, or the hub key has been rotated since.');

        return self::FAILURE;
    }
}
