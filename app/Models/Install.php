<?php

namespace App\Models;

use App\Support\Value;
use Database\Factories\InstallFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $url
 * @property string $environment
 * @property string $key
 * @property Carbon|null $key_rotated_at
 * @property Carbon|null $disabled_at
 * @property bool $is_demo
 * @property string|null $agent_version
 * @property string|null $wp_version
 * @property string|null $php_version
 * @property bool $is_multisite
 * @property Carbon|null $last_ping_at
 * @property int $queue_depth
 * @property Carbon|null $oldest_queued_at
 * @property Carbon|null $last_ship_at
 * @property string|null $clock_skew_seconds
 * @property string|null $last_error
 * @property string|null $last_roster_id
 * @property Carbon|null $last_roster_at
 * @property string|null $blocklist_version
 * @property list<string>|null $disabled_classes
 * @property-read Collection<int, Site> $sites
 */
class Install extends Model
{
    /** @use HasFactory<InstallFactory> */
    use HasFactory;

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $hidden = ['key'];

    protected function casts(): array
    {
        return [
            'key' => 'encrypted',
            'key_rotated_at' => 'datetime',
            'disabled_at' => 'datetime',
            'is_demo' => 'boolean',
            'is_multisite' => 'boolean',
            'last_ping_at' => 'datetime',
            'oldest_queued_at' => 'datetime',
            'last_ship_at' => 'datetime',
            'last_roster_at' => 'datetime',
            'disabled_classes' => 'array',
        ];
    }

    /**
     * Create an install and return it with its plain key. The key is shown once.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: Install, 1: string}
     */
    public static function register(array $attributes): array
    {
        // A ULID turns into its string for strtolower either way; the cast says so.
        // @pest-mutate-ignore: RemoveStringCast
        $publicId = strtolower((string) Str::ulid());
        $key = self::makeKey($publicId);

        $install = self::create($attributes + [
            'public_id' => $publicId,
            'key' => $key,
            'key_rotated_at' => now(),
        ]);

        return [$install, $key];
    }

    public static function makeKey(string $publicId): string
    {
        return $publicId.'.'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function rotateKey(): string
    {
        $key = self::makeKey($this->public_id);
        $this->forceFill(['key' => $key, 'key_rotated_at' => now()])->save();

        return $key;
    }

    /**
     * Red on the Site health page: never pinged, or silent longer than the configured window.
     */
    public function isSilent(): bool
    {
        return $this->last_ping_at === null
            || $this->last_ping_at->lt(now()->subMinutes(Value::int(config('rollcall.silence_minutes'))));
    }

    /**
     * @param  Builder<Install>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('disabled_at');
    }

    /** @return HasMany<Site, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /** @return HasMany<Session, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(Session::class);
    }

    /** @return HasMany<Batch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }

    /**
     * Find or create the site row for a blog ID.
     */
    public function site(int $blogId): Site
    {
        return Site::firstOrCreate(['install_id' => $this->id, 'blog_id' => $blogId]);
    }
}
