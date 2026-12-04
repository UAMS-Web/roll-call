<?php

namespace App\Console\Commands;

use App\Services\GeoIp;
use App\Support\Value;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Downloads the GeoLite2 City and ASN databases, checks their SHA-256, and swaps them in.
 * Old copies are replaced at once, which keeps within the GeoLite EULA's 30-day rule.
 */
class GeoIpUpdate extends Command
{
    protected $signature = 'rollcall:geoip-update';

    protected $description = 'Download the latest free MaxMind GeoLite2 City and ASN databases';

    public function handle(GeoIp $geo): int
    {
        $account = Value::string(config('rollcall.geoip.account_id'));
        $key = Value::string(config('rollcall.geoip.license_key'));
        if ($account === '' || $key === '') {
            $this->error('Set MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY in .env first.');

            return self::FAILURE;
        }

        $dir = Value::string(config('rollcall.geoip.path'));
        // Silenced, because the framework would throw for the warning before the line below could be printed.
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            $this->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        foreach ((array) config('rollcall.geoip.editions') as $edition) {
            $edition = Value::string($edition);

            try {
                $this->updateEdition($edition, $account, $key, $dir);
                $this->info("{$edition}: updated.");
            } catch (RuntimeException|ConnectionException $e) {
                $this->error("{$edition}: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        $geo->reset();
        $this->line('This product includes GeoLite Data created by MaxMind, available from https://www.maxmind.com.');

        return self::SUCCESS;
    }

    private function updateEdition(string $edition, string $account, string $key, string $dir): void
    {
        $base = 'https://download.maxmind.com/geoip/databases/'.$edition.'/download';
        $auth = Http::withBasicAuth($account, $key)->timeout(120)->retry(2, 2000, throw: false);

        $sum = $auth->get($base, ['suffix' => 'tar.gz.sha256']);
        if (! $sum->successful()) {
            throw new RuntimeException('checksum download failed (HTTP '.$sum->status().')');
        }

        $expected = strtolower((string) strtok(trim($sum->body()), " \t"));

        $archive = $dir.'/'.$edition.'.download.tar.gz';
        try {
            $response = $auth->sink($archive)->get($base, ['suffix' => 'tar.gz']);
        } catch (ConnectionException $connectionException) {
            @unlink($archive);
            throw $connectionException;
        }

        if (! $response->successful()) {
            @unlink($archive);
            throw new RuntimeException('download failed (HTTP '.$response->status().')');
        }

        if (! hash_equals($expected, hash_file('sha256', $archive) ?: '')) {
            @unlink($archive);
            throw new RuntimeException('checksum mismatch; kept the previous copy');
        }

        $work = $dir.'/'.$edition.'.extract';
        $this->removeTree($work);
        mkdir($work, 0750, true);
        new PharData($archive)->extractTo($work, null, true);

        $found = null;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work)) as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile() && $file->getFilename() === $edition.'.mmdb') {
                $found = $file->getPathname();
            }
        }

        if ($found === null) {
            $this->removeTree($work);
            @unlink($archive);
            throw new RuntimeException('archive did not contain '.$edition.'.mmdb');
        }

        rename($found, GeoIp::file($edition));
        $this->removeTree($work);
        @unlink($archive);
    }

    private function removeTree(string $path): void
    {
        if (! file_exists($path)) {
            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
