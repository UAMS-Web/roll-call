<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $install_id
 * @property Carbon $sampled_at
 * @property int $open_sessions
 * @property int $active_5m
 */
class ActivitySample extends Model
{
    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    public $timestamps = false;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    // Keep microseconds: a census compares its snapshot time with the newest sample.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['sampled_at' => 'datetime'];
    }
}
