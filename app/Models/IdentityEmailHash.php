<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One salted email hash that belongs to an identity. A merged identity owns several.
 *
 * @property int $id
 * @property int $identity_id
 * @property string $email_hash
 */
class IdentityEmailHash extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Identity, $this> */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }
}
