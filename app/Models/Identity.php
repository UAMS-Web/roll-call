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
 * @property bool $is_web_services
 * @property-read Collection<int, Account> $accounts
 * @property-read Collection<int, IdentityEmailHash> $emailHashes
 * @property-read Collection<int, IdentityNote> $identityNotes
 */
class Identity extends Model
{
    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $hidden = ['email'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'is_web_services' => 'boolean'];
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

    /** @return HasMany<Signal, $this> */
    public function signals(): HasMany
    {
        return $this->hasMany(Signal::class);
    }

    /**
     * Sum of the weights of open signals seen in the scoring window.
     */
    public function score(): int
    {
        // The return type makes an integer of the sum either way; the cast says so.
        // @pest-mutate-ignore: RemoveIntegerCast
        return (int) $this->signals()->open()->recent()->sum('weight');
    }

    /** @return HasMany<IdentityNote, $this> */
    public function identityNotes(): HasMany
    {
        return $this->hasMany(IdentityNote::class)->orderByDesc('created_at');
    }
}
