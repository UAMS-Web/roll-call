<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $install_id
 * @property string|null $batch_id
 * @property Carbon $received_at
 * @property string|null $agent_version
 * @property int $queue_depth
 * @property string|null $clock_skew_seconds
 * @property string|null $last_error
 */
class HealthPing extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
