<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person. Accounts on different installs link here through their email hashes.
 *
 * @property int $id
 * @property string|null $email
 * @property string|null $display_name
 * @property string|null $notes
 * @property-read Collection<int, Account> $accounts
 * @property-read Collection<int, IdentityEmailHash> $emailHashes
 * @property-read Collection<int, IdentityNote> $identityNotes
 */
class Identity extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['email'];

    protected function casts(): array
    {
        return ['email' => 'encrypted'];
    }

    public function label(): string
    {
        return $this->display_name ?: 'Person #'.$this->id;
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /** @return HasMany<IdentityEmailHash, $this> */
    public function emailHashes(): HasMany
    {
        return $this->hasMany(IdentityEmailHash::class);
    }

    /** @return HasMany<IdentityNote, $this> */
    public function identityNotes(): HasMany
    {
        return $this->hasMany(IdentityNote::class)->orderByDesc('created_at');
    }
}
