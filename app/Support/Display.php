<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Formatting helpers for the dashboard. Storage is UTC; display is America/Chicago.
 */
class Display
{
    public static function time(?CarbonInterface $at, string $format = 'M j, g:i a'): string
    {
        if (! $at instanceof CarbonInterface) {
            return '-';
        }

        return $at->copy()->setTimezone(Value::string(config('rollcall.display_timezone')))->format($format);
    }

    public static function ago(?CarbonInterface $at): string
    {
        return $at instanceof CarbonInterface ? $at->diffForHumans(short: true) : 'never';
    }

    /**
     * Raw IP for operators and for recent rows; otherwise the class plus a short hash.
     */
    public static function ip(?User $viewer, ?string $ip, ?string $ipHash, ?CarbonInterface $recordedAt): string
    {
        if ($ip === null || $ip === '') {
            return $ipHash ? 'hash '.substr($ipHash, 0, 10) : '-';
        }

        if ($viewer instanceof User && $viewer->canSeeRawIp($recordedAt instanceof CarbonInterface ? Carbon::instance($recordedAt) : null)) {
            return $ip;
        }

        // substr reads null as an empty string; the cast is for the type.
        // @pest-mutate-ignore: RemoveStringCast
        return 'hash '.substr((string) $ipHash, 0, 10);
    }
}
