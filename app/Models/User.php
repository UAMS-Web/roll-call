<?php

namespace App\Models;

use App\Support\Value;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * A hub user: operator (Web Services), reviewer (read-only, exports), or auditor (read-only, no exports).
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $role
 * @property string|null $totp_secret
 * @property Carbon|null $totp_confirmed_at
 * @property Carbon|null $last_login_at
 * @property Carbon|null $disabled_at
 * @property string|null $entra_object_id
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    public const OPERATOR = 'operator';

    public const REVIEWER = 'reviewer';

    public const AUDITOR = 'auditor';

    protected $fillable = [
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'name',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'email',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'password',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'role',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'totp_secret',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'totp_confirmed_at',
    ];

    protected $hidden = [
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'password',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'remember_token',
        // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
        // @pest-mutate-ignore: RemoveArrayItem
        'totp_secret',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'totp_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function isOperator(): bool
    {
        return $this->role === self::OPERATOR;
    }

    public function canExport(): bool
    {
        return in_array($this->role, [self::OPERATOR, self::REVIEWER], true);
    }

    /**
     * Raw IPs in an export (CSV, JSON, PDF): operators only, at any age. Everyone else gets the IP class
     * and the salted hash, even for a row recorded today (SPEC 8: reviewers cannot export raw IPs).
     */
    public function canExportRawIp(): bool
    {
        return $this->isOperator();
    }

    /**
     * On screen: operators always see raw IPs. Reviewers and auditors only for recent rows.
     */
    public function canSeeRawIp(?Carbon $recordedAt): bool
    {
        if ($this->isOperator()) {
            return true;
        }

        return $recordedAt instanceof Carbon
            && $recordedAt->gte(now()->subDays(Value::int(config('rollcall.raw_ip_days_for_readers'))));
    }
}
