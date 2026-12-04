<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $install_id
 * @property int $blog_id
 * @property string|null $name
 * @property string|null $url
 * @property-read Install $install
 */
class Site extends Model
{
    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }

    public function label(): string
    {
        return $this->name ?: ($this->url ?: 'blog '.$this->blog_id);
    }
}
