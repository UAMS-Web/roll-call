<?php

namespace App\Ingest;

/**
 * The hub's backstop behind the agent's own rules: forbidden meta keys at any depth are removed, and
 * email addresses in logins, labels, and meta text are masked (first character, ***, domain).
 */
class Scrubber
{
    private const string EMAIL = '/([A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/';

    // A property default has no line a test covers, so a run cannot reach it; ScrubberTest asserts the 0.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $changes = 0;

    /**
     * @param  array<array-key, mixed>  $meta
     * @param  array<string, int|string>  $forbidden  lowercase key => anything
     * @return array<array-key, mixed>
     */
    public function meta(array $meta, array $forbidden): array
    {
        foreach ($meta as $key => $value) {
            if (is_string($key) && isset($forbidden[strtolower($key)])) {
                unset($meta[$key]);
                $this->changes++;

                continue;
            }

            if (is_array($value)) {
                $meta[$key] = $this->meta($value, $forbidden);
            } elseif (is_string($value)) {
                $meta[$key] = $this->text($value);
            }
        }

        return $meta;
    }

    public function text(?string $value): ?string
    {
        // The `@` test only saves a pattern pass: without it a string holding none comes back unchanged anyway.
        // @pest-mutate-ignore: BooleanOrToBooleanAnd
        if ($value === null || ! str_contains($value, '@')) {
            return $value;
        }

        // Any negative limit means no limit, and preg_replace fails only on a broken pattern.
        // @pest-mutate-ignore: DecrementInteger, RemoveStringCast
        $masked = (string) preg_replace(self::EMAIL, '$1***@$2', $value, -1, $count);
        $this->changes += $count;

        return $masked;
    }
}
