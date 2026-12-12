<?php

namespace App\Models;

use App\Support\Value;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A finding about a person (or, for install_silent and failed_login_burst, about an install).
 *
 * @property int $id
 * @property int|null $identity_id
 * @property int|null $install_id
 * @property string $kind
 * @property int $weight
 * @property string $fingerprint
 * @property string $evidence
 * @property array<string, mixed>|null $context
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property int|null $acknowledged_by
 * @property Carbon|null $acknowledged_at
 * @property string|null $acknowledged_note
 * @property Carbon|null $snoozed_until
 * @property bool $backfill
 * @property-read Identity|null $identity
 * @property-read Install|null $install
 * @property-read User|null $acknowledger
 */
class Signal extends Model
{
    /** @var array<string, string> */
    public const LABELS = [
        'concurrent_ips' => 'Sessions from different IPs at once',
        'concurrent_agents' => 'Sessions in different browsers at once',
        'impossible_travel' => 'Impossible travel',
        'new_network' => 'New kind of network',
        'off_hours' => 'Off-hours login',
        'dormant_reactivated' => 'Dormant account used again',
        'fail_then_success' => 'Failures, then success from a new IP',
        'ip_many_accounts' => 'One IP, many people',
        'app_password_new_ip' => 'Application password from a new IP',
        'address_known_elsewhere' => 'Address seen before only on other installs',
        'broad_admin' => 'Broad administrator access',
        'privilege_escalation' => 'Privilege escalation',
        'platform_change' => 'Platform change outside Web Services',
        'install_silent' => 'Install stopped reporting',
        'failed_login_burst' => 'Failed-login burst',
    ];

    // A property default has no line a test covers, so a run cannot reach it; ModelsTest asserts it.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'weight' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'backfill' => 'boolean',
        ];
    }

    public function label(): string
    {
        return self::LABELS[$this->kind] ?? $this->kind;
    }

    public function isOpen(): bool
    {
        return $this->acknowledged_at === null && ($this->snoozed_until === null || $this->snoozed_until->isPast());
    }

    /**
     * Not acknowledged and not snoozed.
     *
     * @param  Builder<Signal>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
    }

    /**
     * Shown in the Alerts section: weight at or above the alert weight, inventory signals excluded.
     *
     * @param  Builder<Signal>  $query
     */
    public function scopeAlertable(Builder $query): void
    {
        $query->where('weight', '>=', Value::int(config('rollcall.signals.alert_weight')))->where('kind', '!=', 'broad_admin');
    }

    /**
     * A Markdown summary to paste into a ticket.
     */
    public function ticketMarkdown(): string
    {
        $tz = Value::string(config('rollcall.display_timezone'));
        $lines = [
            '## Roll Call: '.$this->label(),
            '',
            '- **Who:** '.($this->identity?->label() ?? $this->install->name ?? 'the estate'),
            '- **Weight:** '.$this->weight,
            '- **First seen:** '.$this->first_seen_at->copy()->setTimezone($tz)->format('Y-m-d g:i a').' Central',
            '- **Last seen:** '.$this->last_seen_at->copy()->setTimezone($tz)->format('Y-m-d g:i a').' Central',
            '- **Signal ID:** '.$this->id,
            '',
            '**Evidence:** '.$this->evidence,
            '',
            'Link: '.($this->identity_id ? route('person', $this->identity_id) : route('alerts')),
        ];

        return implode("\n", $lines);
    }

    /**
     * Seen within the scoring window (7 days by default).
     *
     * @param  Builder<Signal>  $query
     */
    public function scopeRecent(Builder $query): void
    {
        $query->where('last_seen_at', '>=', now()->subDays(Value::int(config('rollcall.signals.score_days'))));
    }

    /** @return BelongsTo<Identity, $this> */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    /** @return BelongsTo<Install, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(Install::class);
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
