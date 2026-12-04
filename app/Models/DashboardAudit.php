<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Append-only record of hub access.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $action
 * @property string|null $target
 * @property array<string, mixed>|null $detail
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon $occurred_at
 */
class DashboardAudit extends Model
{
    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    public $timestamps = false;

    protected $table = 'dashboard_audit';

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['detail' => 'array', 'occurred_at' => 'datetime'];
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    public static function record(string $action, ?string $target = null, array $detail = [], ?int $userId = null, ?Request $request = null): self
    {
        $request ??= request();

        return self::create([
            'user_id' => $userId ?? $request->user()?->getKey(),
            'action' => $action,
            'target' => $target !== null ? mb_substr($target, 0, 255) : null,
            'detail' => $detail ?: null,
            'ip' => $request->ip(),
            // mb_substr reads a missing user agent as an empty string; the cast is for the type.
            // @pest-mutate-ignore: RemoveStringCast
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512) ?: null,
            'occurred_at' => now(),
        ]);
    }
}
