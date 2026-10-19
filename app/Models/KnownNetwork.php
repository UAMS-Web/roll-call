<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $cidr
 * @property string $label
 * @property string $ip_class
 * @property string|null $notes
 */
class KnownNetwork extends Model
{
    protected $guarded = ['id'];
}
