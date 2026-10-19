<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $dedupe_key
 * @property string $kind
 * @property int|null $signal_id
 * @property string $subject
 * @property list<string> $channels
 * @property Carbon $sent_at
 */
class AlertNotification extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['channels' => 'array', 'sent_at' => 'datetime'];
    }
}
