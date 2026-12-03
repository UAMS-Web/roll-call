<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Stringable;

/**
 * Reads a value whose type the code cannot know (config, request input, JSON, database rows) as the
 * type it is used as. A scalar or null converts exactly as a PHP cast would. Anything else is refused
 * instead of becoming "Array", 1, or a fatal error. The message names the type, never the value.
 */
final class Value
{
    public static function string(mixed $value): string
    {
        if ($value === null || is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw self::refused('string', $value);
    }

    public static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : self::string($value);
    }

    public static function int(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw self::refused('int', $value);
    }

    public static function float(mixed $value): float
    {
        if ($value === null || is_scalar($value)) {
            return (float) $value;
        }

        throw self::refused('float', $value);
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function array(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        throw self::refused('array', $value);
    }

    /**
     * An array (or null) whose members each read as a string. Keys are kept.
     *
     * @return array<array-key, string>
     */
    public static function strings(mixed $value): array
    {
        return array_map(self::string(...), self::array($value));
    }

    private static function refused(string $wanted, mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException('Expected a value readable as '.$wanted.', got '.get_debug_type($value).'.');
    }
}
