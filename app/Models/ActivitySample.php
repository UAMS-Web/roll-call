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
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sampled_at' => 'datetime'];
    }
}
