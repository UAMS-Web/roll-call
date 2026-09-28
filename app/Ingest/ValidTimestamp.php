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

        $normalized = preg_replace('/(Z|\+00:00|-00:00)$/', '', $value);
        $formats = str_contains((string) $normalized, '.') ? ['Y-m-d\TH:i:s.u'] : ['Y-m-d\TH:i:s'];
        foreach ($formats as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, (string) $normalized);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return;
            }
        }

        $fail('invalid');
    }
}
