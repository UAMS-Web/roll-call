<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Signs export manifests so a reviewer can later prove a PDF summary or JSON export came from this hub
 * unchanged. The key is derived from APP_KEY; rotating APP_KEY makes old signatures unverifiable.
 */
class ExportSigner
{
    public static function sign(string $manifest): string
    {
        return hash_hmac('sha256', $manifest, 'rollcall-export|'.Value::string(config('app.key')));
    }

    public static function verify(string $manifest, string $signature): bool
    {
        return hash_equals(self::sign($manifest), strtolower(trim($signature)));
    }

    /**
     * SHA-256 of export rows in one fixed encoding. A JSON export's manifest carries it; the verifier decodes
     * the file and hashes the rows again, so layout and whitespace do not matter but any changed value does.
     *
     * @param  array<int, mixed>  $rows
     */
    public static function rowsHash(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
