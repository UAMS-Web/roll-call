<?php

use App\Ingest\Scrubber;
use App\Ingest\ValidTimestamp;
use Illuminate\Support\Facades\Validator;

it('masks every address and counts each one', function (): void {
    $scrubber = new Scrubber;

    expect($scrubber->changes)->toBe(0)
        ->and($scrubber->text('a@example.org wrote to bee@example.org and c@example.org'))->toBe('a***@example.org wrote to b***@example.org and c***@example.org')
        ->and($scrubber->changes)->toBe(3);
});

it('leaves text with no address as it was, null included', function (?string $value): void {
    $scrubber = new Scrubber;

    expect($scrubber->text($value))->toBe($value)->and($scrubber->changes)->toBe(0);
})->with([null, '', 'no address here', 'ends in @']);

it('removes forbidden keys at any depth and masks the text that stays', function (): void {
    $scrubber = new Scrubber;
    $meta = ['Password' => 'x', 'note' => 'a@example.org', 'nested' => ['token' => 'y', 5 => 'kept', 'n' => 3]];

    expect($scrubber->meta($meta, ['password' => 0, 'token' => 1]))->toBe(['note' => 'a***@example.org', 'nested' => [5 => 'kept', 'n' => 3]])
        ->and($scrubber->changes)->toBe(3);
});

it('accepts only a real UTC moment written in full or short of padding', function (mixed $value, bool $accepted): void {
    expect(Validator::make(['at' => $value], ['at' => [new ValidTimestamp]])->passes())->toBe($accepted);
})->with([
    'seconds' => ['2026-01-02T03:04:05Z', true],
    'microseconds' => ['2026-01-02T03:04:05.123456Z', true],
    'one fraction digit' => ['2026-01-02T03:04:05.1Z', true],
    'plus zero offset' => ['2026-01-02T03:04:05+00:00', true],
    'minus zero offset' => ['2026-01-02T03:04:05-00:00', true],
    'no zone (the pattern in Rules refuses it)' => ['2026-01-02T03:04:05', true],
    'unpadded month, day and hour' => ['2026-1-2T3:04:05Z', true],
    'unpadded minute and second' => ['2026-01-02T03:4:5Z', false],
    'a leap day' => ['2028-02-29T00:00:00Z', true],
    'not a leap day' => ['2026-02-29T00:00:00Z', false],
    'February 30' => ['2026-02-30T00:00:00Z', false],
    'hour 25' => ['2026-01-02T25:00:00Z', false],
    'month 13' => ['2026-13-02T00:00:00.5Z', false],
    'another offset' => ['2026-01-02T03:04:05+05:00', false],
    'trailing text' => ['2026-01-02T03:04:05Zx', false],
    'a space' => ['2026-01-02 03:04:05', false],
    'a number' => [20260102, false],
    'a list' => [['2026-01-02T03:04:05Z'], false],
]);
