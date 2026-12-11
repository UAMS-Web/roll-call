<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Value;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * When a scheduled job last finished. The time is the moment that run began: what arrived after it
 * has not been looked at.
 *
 * @property string $name
 * @property Carbon $ran_at
 */
class Heartbeat extends Model
{
    public const SIGNALS = 'signals';

    protected $primaryKey = 'name';

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    public $incrementing = false;

    protected $keyType = 'string';

    // As above.
    // @pest-mutate-ignore: FalseToTrue
    public $timestamps = false;

    // Its only columns are the name and the time, both written by beat().
    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['ran_at' => 'datetime'];
    }

    public static function last(string $name): ?Carbon
    {
        return self::query()->find($name)?->ran_at;
    }

    public static function beat(string $name, Carbon $at): void
    {
        self::query()->updateOrCreate(['name' => $name], ['ran_at' => $at]);
    }

    /** When the signal rules last finished, if that is longer ago than it should ever be. */
    public static function signalsStoppedAt(): ?Carbon
    {
        $last = self::last(self::SIGNALS);

        return $last?->lt(now()->subMinutes(Value::int(config('rollcall.signals.stopped_minutes')))) ? $last : null;
    }
}
