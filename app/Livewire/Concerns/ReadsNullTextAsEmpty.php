<?php

namespace App\Livewire\Concerns;

use ReflectionProperty;

/**
 * Livewire unsets a `string` property that a hand-edited request sets to null, and the next read of it is
 * a server error. This puts an empty string back, which the validation rules then read as a missing value.
 */
trait ReadsNullTextAsEmpty
{
    public function updatedReadsNullTextAsEmpty(string $property, mixed $value): void
    {
        // A path into an array names no property, and a `?string` one keeps its null.
        if ($value === null && property_exists($this, $property) && (string) new ReflectionProperty($this, $property)->getType() === 'string') {
            $this->{$property} = '';
        }
    }
}
