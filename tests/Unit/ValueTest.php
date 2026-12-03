<?php

use App\Support\Value;

it('reads a scalar or null exactly as a cast would', function (mixed $value): void {
    expect(Value::string($value))->toBe((string) $value)
        ->and(Value::int($value))->toBe((int) $value)
        ->and(Value::float($value))->toBe((float) $value);
})->with([null, true, false, 0, 42, -7, 1.9, '', '12', '12abc', 'abc', ' 3.5']);

it('reads a stringable object as a string', function (): void {
    expect(Value::string(new class implements Stringable
    {
        public function __toString(): string
        {
            return 'seen';
        }
    }))->toBe('seen');
});

it('keeps null as null only where asked to', function (): void {
    expect(Value::nullableString(null))->toBeNull()
        ->and(Value::nullableString(0))->toBe('0')
        ->and(Value::array(null))->toBe([])
        ->and(Value::strings(null))->toBe([]);
});

it('reads each member of a list as a string and keeps the keys', function (): void {
    expect(Value::strings([3 => 5, 'a' => null, 9 => 'x']))->toBe([3 => '5', 'a' => '', 9 => 'x']);
});

it('refuses what it cannot read, naming the type and never the value', function (Closure $read, string $message): void {
    expect($read)->toThrow(InvalidArgumentException::class, $message);

    try {
        $read();
    } catch (InvalidArgumentException $invalidArgumentException) {
        expect($invalidArgumentException->getMessage())->not->toContain('hunter2');
    }
})->with([
    'array as string' => [fn (): mixed => Value::string(['hunter2']), 'Expected a value readable as string, got array.'],
    'object as string' => [fn (): mixed => Value::string((object) ['p' => 'hunter2']), 'got stdClass.'],
    'array as int' => [fn (): mixed => Value::int(['hunter2']), 'Expected a value readable as int, got array.'],
    'array as float' => [fn (): mixed => Value::float(['hunter2']), 'Expected a value readable as float, got array.'],
    'string as array' => [fn (): mixed => Value::array('hunter2'), 'Expected a value readable as array, got string.'],
    'blank string as array' => [fn (): mixed => Value::array(''), 'Expected a value readable as array, got string.'],
    'nested member as string' => [fn (): mixed => Value::strings([['hunter2']]), 'Expected a value readable as string, got array.'],
]);
