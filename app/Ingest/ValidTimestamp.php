<?php

namespace App\Ingest;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A UTC timestamp like 2026-09-28T17:00:00.123456Z that is also a real moment (no hour 25, no
 * February 30). The pattern check lives in Rules::TIMESTAMP; this catches values it lets through.
 */
class ValidTimestamp implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('invalid');

            return;
        }

        // preg_replace fails only on a broken pattern; the cast is for the type.
        // @pest-mutate-ignore: RemoveStringCast
        $normalized = (string) preg_replace('/(Z|\+00:00|-00:00)$/', '', $value);
        $format = str_contains($normalized, '.') ? 'Y-m-d\TH:i:s.u' : 'Y-m-d\TH:i:s';

        DateTimeImmutable::createFromFormat($format, $normalized);

        // False only when the parse raised neither an error nor a warning (PHP 8.2 and later).
        if (DateTimeImmutable::getLastErrors() === false) {
            return;
        }

        $fail('invalid');
    }
}
