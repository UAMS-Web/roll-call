<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ExportSigner;
use App\Support\Value;
use Illuminate\Console\Command;
use JsonException;

class VerifyExport extends Command
{
    protected $signature = 'rollcall:verify-export
        {manifest? : The manifest text printed at the end of the PDF summary}
        {signature? : The signature printed under it}
        {--json= : Path to a JSON export instead; checks its signature and that no row was changed}';

    protected $description = 'Check that an export summary or JSON export was produced by this hub and not changed';

    public function handle(): int
    {
        $jsonPath = $this->option('json');
        if (is_string($jsonPath)) {
            return $this->verifyJson($jsonPath);
        }

        $manifest = $this->argument('manifest');
        $signature = $this->argument('signature');
        if (! is_string($manifest) || ! is_string($signature)) {
            $this->error('Give the manifest and signature from a PDF summary, or --json=path for a JSON export.');

            return self::FAILURE;
        }

        if (ExportSigner::verify($manifest, $signature)) {
            $this->info('Valid: this hub produced this manifest, and it has not been changed.');

            return self::SUCCESS;
        }

        return $this->notValid();
    }

    /**
     * A JSON export holds its manifest, the signature, and the rows. The signature proves the manifest;
     * the manifest's events_sha256 proves the rows.
     */
    private function verifyJson(string $path): int
    {
        $raw = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            $this->error('Cannot read '.$path.'.');

            return self::FAILURE;
        }

        try {
            $export = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('Not valid: the file is not JSON.');

            return self::FAILURE;
        }

        if (! is_array($export) || ! is_string($export['manifest'] ?? null) || ! is_string($export['signature'] ?? null)
            || ! is_array($export['events'] ?? null) || ! array_is_list($export['events'])) {
            $this->error('Not valid: this is not a Roll Call JSON export (manifest, signature, or events missing).');

            return self::FAILURE;
        }

        if (! ExportSigner::verify($export['manifest'], $export['signature'])) {
            return $this->notValid();
        }

        // The manifest is signed, so from here on it is trusted and the rows are checked against it.
        $manifest = json_decode($export['manifest'], true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== 'json' || ! is_string($manifest['events_sha256'] ?? null)) {
            $this->error('Not valid: the manifest is not a JSON export manifest.');

            return self::FAILURE;
        }

        $events = $export['events'];
        $batches = (array) ($manifest['batches'] ?? []);
        $rowBatches = array_map(fn ($row): ?string => self::batchPair($row, 'batch_id', 'batch_body_sha256'), $events);
        $listed = is_array($export['batches'] ?? null)
            ? array_map(fn ($b): ?string => self::batchPair($b, 'id', 'body_sha256'), $export['batches'])
            : null;

        if (! hash_equals($manifest['events_sha256'], ExportSigner::rowsHash($events))
            || count($events) !== ($manifest['rows'] ?? null)
            || in_array(null, $rowBatches, true)
            || array_diff($rowBatches, Value::strings($batches)) !== []
            || ($listed !== null && $listed !== $batches)) {
            $this->error('Not valid: the signature is good, but rows or batch hashes were changed, added, or removed after export.');

            return self::FAILURE;
        }

        if (! $this->digestsMatch($manifest, $events, $export['batches'] ?? null)) {
            $this->error('Not valid: the signature is good, but row hashes or batch digests do not match the manifest.');

            return self::FAILURE;
        }

        $this->info('Valid: this hub produced this export, and none of its '.count($events).' rows has been changed.');

        return self::SUCCESS;
    }

    /**
     * The `id:hash` text the manifest lists a batch as: empty for an entry that is no object, and null where a
     * field is not text, which no manifest can list.
     */
    private static function batchPair(mixed $entry, string $idKey, string $hashKey): ?string
    {
        if (! is_array($entry)) {
            return '';
        }

        $id = $entry[$idKey] ?? '';
        $hash = $entry[$hashKey] ?? '';

        return is_scalar($id) && is_scalar($hash) ? $id.':'.$hash : null;
    }

    /**
     * Row hashes cannot be recomputed from an export (it masks or omits the stored IP and leaves out other
     * stored fields), so this only checks that every row of a hashed batch has one and names the digest the
     * signed manifest pins for its batch. rollcall:verify-integrity recomputes them from the database.
     * Exports made before digests existed have no events_digests in the manifest and skip this.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<mixed>  $events
     */
    private function digestsMatch(array $manifest, array $events, mixed $listed): bool
    {
        if (! array_key_exists('events_digests', $manifest)) {
            return true;
        }

        $digests = [];
        foreach ((array) $manifest['events_digests'] as $pair) {
            [$id, $digest] = explode(':', Value::string($pair), 2) + [1 => ''];
            $digests[$id] = $digest;
        }

        foreach ($events as $row) {
            if (! is_array($row)) {
                return false;
            }

            $pinned = $digests[Value::string($row['batch_id'] ?? '')] ?? null;
            $hash = $row['row_hash'] ?? null;
            $hashed = is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1;
            if (($row['batch_events_digest'] ?? null) !== $pinned || ($pinned === null ? $hash !== null : ! $hashed)) {
                return false;
            }
        }

        return array_all(is_array($listed) ? $listed : [], fn ($batch): bool => is_array($batch) && ($batch['events_digest'] ?? null) === ($digests[Value::string($batch['id'] ?? '')] ?? null));
    }

    private function notValid(): int
    {
        $this->error('Not valid: the manifest was changed, was produced elsewhere, or the hub key has been rotated since.');

        return self::FAILURE;
    }
}
