<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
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

    /**
     * An install reports this address and an operator clicks it, so only a web address is stored or read.
     * Any other scheme (`javascript:`) could run in the operator's browser.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function url(): Attribute
    {
        return Attribute::make(get: self::webAddress(...), set: self::webAddress(...));
    }

    private static function webAddress(mixed $address): ?string
    {
        return is_string($address) && preg_match('~\Ahttps?://~i', $address) === 1 ? $address : null;
    }

    public function label(): string
    {
        return $this->name ?: ($this->url ?: 'blog '.$this->blog_id);
    }
}
