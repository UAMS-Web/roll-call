<?php

declare(strict_types=1);

namespace App\Support;

/**
 * IPv4-mapped IPv6 (::ffff:a.b.c.d), read as the IPv4 it names.
 */
class MappedIpv4
{
    /**
     * The IPv4 address a mapped address stands for, or null for any other.
     */
    public static function address(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        $packed = (string) inet_pton($ip);

        // Ten zero bytes and two of ones mark a mapped address.
        return str_starts_with(bin2hex($packed), str_repeat('0', 20).'ffff') ? (string) inet_ntop(substr($packed, 12)) : null;
    }

    /**
     * A range written in mapped form as the IPv4 range it covers; any other as it is.
     */
    public static function range(string $range): string
    {
        [$ip, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $mapped = self::address((string) $ip);

        if ($mapped === null || ($bits !== null && (int) $bits < 96)) {
            return $range;
        }

        return $bits === null ? $mapped : $mapped.'/'.((int) $bits - 96);
    }
}
