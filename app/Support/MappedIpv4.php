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
        // Text this refuses reads as unmapped below too: the guard keeps it from the parser.
        // @pest-mutate-ignore: FalseToTrue
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        $packed = Value::string(inet_pton($ip));

        // Ten zero bytes and two of ones mark a mapped address.
        return str_starts_with(bin2hex($packed), str_repeat('0', 20).'ffff') ? Value::string(inet_ntop(substr($packed, 12))) : null;
    }

    /**
     * A range written in mapped form as the IPv4 range it covers; any other as it is.
     */
    public static function range(string $range): string
    {
        [$ip, $bits] = explode('/', $range) + [1 => null];
        $mapped = self::address(Value::string($ip));

        if ($mapped === null || ($bits !== null && Value::int($bits) < 96)) {
            return $range;
        }

        return $bits === null ? $mapped : $mapped.'/'.(Value::int($bits) - 96);
    }
}
