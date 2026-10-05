<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Signs export manifests so a reviewer can later prove a PDF summary came from this hub unchanged.
 * The key is derived from APP_KEY; rotating APP_KEY makes old signatures unverifiable.
 */
class ExportSigner
{
    public static function sign(string $manifest): string
    {
        return hash_hmac('sha256', $manifest, 'rollcall-export|'.config('app.key'));
    }

    public static function verify(string $manifest, string $signature): bool
    {
        return hash_equals(self::sign($manifest), strtolower(trim($signature)));
    }
}
