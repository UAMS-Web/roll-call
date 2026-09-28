<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string|null $email_hash
 * @property string|null $email
 * @property string|null $display_name
 * @property string|null $notes
 */
class Identity extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['email'];

    protected function casts(): array
    {
        return ['email' => 'encrypted'];
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }
}
