<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Event;
use App\Models\Identity;
use App\Models\Install;
use App\Models\Session;
use App\Models\Signal;
use App\Support\Value;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The signal rules from SPEC section 5. Each rule is idempotent: a finding has a fingerprint, and
 * seeing it again only moves last_seen_at. Evidence sentences never contain a raw IP address (they
 * outlive the 30-day raw IP retention); they use the IP class, city, and a short hash instead.
 */
class SignalEngine
{
    /** @var list<Signal> Signals created during this run. */
    private array $created = [];

    /** @var array<int, int|null> account id => identity id */
    private array $identityOf = [];

    /** Events received after this moment are checked (or, for a backfill, events that occurred after it). */
    private Carbon $from;

    /** A normal run checks what arrived in this many minutes. */
    public const WINDOW_MINUTES = 30;

    /** Network classes many people share, where one address says little about one person. */
    private const array SHARED_NETWORKS = ['uams', 'va', 'ach'];

    // A property default has no covered line, and run() sets it before anything reads it.
    // @pest-mutate-ignore: FalseToTrue
    private bool $backfill = false;

    /**
     * A normal run checks events that arrived in the last 30 minutes (the job runs every 5, so each
     * event is seen a few times and a late batch is never missed). A backfill checks every event that
     * occurred after $backfillFrom. With $receivedFrom, a run checks events that arrived since then.
     *
     * A rule that fails is reported and named in the result, and does not stop the others.
     *
     * @return array{created: list<Signal>, touched: int, failed: list<string>}
     */
    public function run(?Carbon $now = null, ?Carbon $backfillFrom = null, ?Carbon $receivedFrom = null): array
    {
        $now ??= now();
        $this->created = [];
        $this->backfill = $backfillFrom instanceof Carbon;
        $this->from = $backfillFrom ?? $receivedFrom ?? $now->copy()->subMinutes(self::WINDOW_MINUTES);
        $since = $now->copy()->subHours(Value::int(config('rollcall.signals.lookback_hours')));
        $touched = 0;

        $logins = $this->fresh(Event::query()->where('event', 'login.success'))
            ->whereNotNull('account_id')
            ->orderBy('occurred_at')
            ->get();
        $this->loadIdentities($logins->pluck('account_id')->all());

        $rules = [
            'concurrent_sessions' => fn (): int => $this->concurrentSessions($now, $since),
            'impossible_travel' => fn (): int => $this->impossibleTravel($logins),
            'new_network' => fn (): int => $this->newNetwork($logins),
            'off_hours' => fn (): int => $this->offHours($logins),
            'dormant_reactivated' => fn (): int => $this->dormantReactivated($logins),
            'fail_then_success' => fn (): int => $this->failThenSuccess($logins),
            'ip_many_accounts' => fn (): int => $this->ipManyAccounts($now),
            'app_password_new_ip' => $this->appPasswordNewIp(...),
            'address_known_elsewhere' => $this->addressKnownElsewhere(...),
            'broad_admin' => fn (): int => $this->broadAdmin($now),
            'privilege_escalation' => $this->privilegeEscalation(...),
            'platform_change' => $this->platformChange(...),
            'install_silent' => fn (): int => $this->installSilent($now),
            'failed_login_burst' => fn (): int => $this->failedLoginBurst($since),
        ];
        $failed = [];

        foreach ($rules as $rule => $check) {
            try {
                $touched += $check();
            } catch (Throwable $e) {
                report($e);
                $failed[] = $rule;
            }
        }

        return ['created' => $this->created, 'touched' => $touched, 'failed' => $failed];
    }

    /**
     * concurrent_ips and concurrent_agents: sessions started within the lookback window that are all
     * still open, for one person, from different addresses or different browser families.
     */
    private function concurrentSessions(Carbon $now, Carbon $since): int
    {
        $sessions = Session::query()
            ->open()
            ->whereNotNull('account_id')
            ->where(fn ($q) => $q->where('login_at', '>=', $since)->orWhere(fn ($q) => $q->whereNull('login_at')->where('first_seen_at', '>=', $since)))
            ->get();
        $this->loadIdentities($sessions->pluck('account_id')->all());
        $count = 0;

        foreach ($sessions->groupBy(fn (Session $s): int => $this->identityId($s->account_id) ?? 0) as $identityId => $group) {
            if ($identityId === 0) {
                continue;
            }

            $key = $group->pluck('id')->sort()->implode(',');

            if ($group->pluck('ip_hash')->filter()->unique()->count() >= 2) {
                $classes = $group->pluck('ip_class')->unique();
                $parts = $group->unique('ip_hash')->sortBy('login_at')->map(fn (Session $s): string => $this->where($s->ip_class, $s->geo_city, $s->geo_region, $s->ip_hash).' since '.$this->at($s->login_at ?? $s->first_seen_at));
                // The group key is already an integer; the cast is for the type.
                // @pest-mutate-ignore: RemoveIntegerCast
                $this->raise('concurrent_ips', (int) $identityId, null, $classes->count() > 1 ? 6 : 3, 'i'.$identityId.':'.sha1($key),
                    'Sessions open at the same time from '.$parts->implode(' and ').'.', ['sessions' => $group->pluck('id')->values()->all()], $now);
                $count++;
            }

            if ($group->pluck('ua_family')->filter()->unique()->count() >= 2) {
                $families = $group->map(fn (Session $s): string => trim(($s->ua_family ?? '?').' on '.($s->ua_os ?? '?')))->unique()->values();
                // As above.
                // @pest-mutate-ignore: RemoveIntegerCast
                $this->raise('concurrent_agents', (int) $identityId, null, 2, 'i'.$identityId.':'.sha1($key),
                    'Sessions open at the same time in '.$families->implode(' and ').'.', ['sessions' => $group->pluck('id')->values()->all()], $now);
                $count++;
            }
        }

        return $count;
    }

    /**
     * impossible_travel: two consecutive logins, both with a city and coordinates, farther apart than
     * 900 km/h allows.
     * Country-level locations (no city) are skipped because their coordinates are a country's center.
     *
     * @param  Collection<int, Event>  $logins
     */
    private function impossibleTravel(Collection $logins): int
    {
        $count = 0;
        $maxSpeed = Value::float(config('rollcall.signals.max_speed_kmh'));

        foreach ($this->byIdentity($logins) as $identityId => $events) {
            $located = $events->filter(fn (Event $e): bool => $e->geo_city !== null && $e->geo_lat !== null && $e->geo_lon !== null)->values();
            // Each login is compared with the last on-time login before it, so a late one is checked
            // but never stands between two others (see onTime()). Until this run has an on-time login,
            // that is the person's stored history.
            $onTime = $this->onTime(Event::query()->whereIn('id', $located->pluck('id')))->pluck('id')->flip();
            $last = null;

            foreach ($located as $b) {
                $anchor = $last ?? $this->previousLocatedLogin($identityId, $b);
                if ($onTime->has($b->id)) {
                    $last = $b;
                }

                if (! $anchor instanceof Event) {
                    continue;
                }

                $km = $this->distanceKm(
                    // The filter above leaves no login without both coordinates, and a number or its text reads the same.
                    // @pest-mutate-ignore: RemoveDoubleCast
                    (float) $anchor->geo_lat,
                    // As above.
                    // @pest-mutate-ignore: RemoveDoubleCast
                    (float) $anchor->geo_lon,
                    // As above.
                    // @pest-mutate-ignore: RemoveDoubleCast
                    (float) $b->geo_lat,
                    // As above.
                    // @pest-mutate-ignore: RemoveDoubleCast
                    (float) $b->geo_lon,
                );
                // Only a distance of exactly 100.0 tells these apart, and no stored (four-decimal) coordinates are known to give one.
                // @pest-mutate-ignore: SmallerToSmallerOrEqual
                if ($km < 100) {
                    continue;
                }

                // The logins are in order, so the signed difference is the same.
                // @pest-mutate-ignore: TrueToFalse
                $hours = max($anchor->occurred_at->diffInSeconds($b->occurred_at, true) / 3600, 1 / 60);
                $speed = $km / $hours;
                if ($speed <= $maxSpeed) {
                    continue;
                }

                $this->raise('impossible_travel', $identityId, null, 8, 'e'.$anchor->id.':'.$b->id,
                    sprintf('Logged in from %s at %s, then from %s at %s: %s km in %s, about %s km/h.',
                        $this->place($anchor), $this->at($anchor->occurred_at), $this->place($b), $this->at($b->occurred_at),
                        number_format($km), $this->duration($hours), number_format($speed)),
                    ['events' => [$anchor->id, $b->id]], $b->occurred_at);
                $count++;
            }
        }

        return $count;
    }

    /**
     * new_network: a login from an IP class the person has never logged in from before.
     *
     * @param  Collection<int, Event>  $logins
     */
    private function newNetwork(Collection $logins): int
    {
        $count = 0;
        foreach ($logins as $e) {
            $identityId = $this->identityId($e->account_id);
            if ($identityId === null || $e->ip_class === 'unknown') {
                continue;
            }

            $earlier = $this->identityLogins($identityId)->where('occurred_at', '<', $e->occurred_at);
            if (! (clone $earlier)->exists() || (clone $earlier)->where('ip_class', $e->ip_class)->exists()) {
                continue;
            }

            $this->raise('new_network', $identityId, $e->install_id, 2, 'e'.$e->id,
                'First login ever from a '.$e->ip_class.' network: '.$this->place($e).' at '.$this->at($e->occurred_at).'.', ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * off_hours: any login from midnight to 5 a.m. Central; outside 6 a.m. to 8 p.m. Central on
     * weekdays unless the person's own history (three weeks or more) shows that hour is normal for them.
     *
     * @param  Collection<int, Event>  $logins
     */
    private function offHours(Collection $logins): int
    {
        $count = 0;
        // The config file always gives an array; the cast is for the type.
        // @pest-mutate-ignore: RemoveArrayCast
        $c = (array) config('rollcall.signals');
        $tz = Value::string(config('rollcall.display_timezone'));

        foreach ($logins as $e) {
            $identityId = $this->identityId($e->account_id);
            if ($identityId === null) {
                continue;
            }

            $local = $e->occurred_at->copy()->setTimezone($tz);
            $night = $local->hour >= Value::int($c['night_start_hour']) && $local->hour < Value::int($c['night_end_hour']);
            $inWindow = ! $local->isWeekend() && $local->hour >= Value::int($c['work_start_hour']) && $local->hour < Value::int($c['work_end_hour']);
            if ($inWindow) {
                continue;
            }

            if (! $night && $this->hourIsNormalFor($identityId, $e, $local)) {
                continue;
            }

            $this->raise('off_hours', $identityId, $e->install_id, 1, 'e'.$e->id,
                'Login at '.$local->format('D g:i a').' Central'.($night ? ' (overnight)' : '').' from '.$this->place($e).'.', ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * dormant_reactivated: the first login after 120 days or more without one.
     *
     * @param  Collection<int, Event>  $logins
     */
    private function dormantReactivated(Collection $logins): int
    {
        $count = 0;
        $days = Value::int(config('rollcall.signals.dormant_days'));
        foreach ($logins as $e) {
            $identityId = $this->identityId($e->account_id);
            if ($identityId === null) {
                continue;
            }

            $prev = $this->identityLogins($identityId)->where('occurred_at', '<', $e->occurred_at)->max('occurred_at');
            if ($prev === null) {
                continue;
            }

            // The earlier login is before this one, so the signed difference is the same.
            // @pest-mutate-ignore: TrueToFalse
            $gap = Value::int(Carbon::parse(Value::string($prev))->diffInDays($e->occurred_at, true));
            if ($gap < $days) {
                continue;
            }

            $this->raise('dormant_reactivated', $identityId, $e->install_id, 3, 'e'.$e->id,
                "First login in {$gap} days, at ".$this->at($e->occurred_at).' from '.$this->place($e).'.', ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * fail_then_success: three or more failures for the login within 15 minutes, then a success
     * from an address the person has never used.
     *
     * @param  Collection<int, Event>  $logins
     */
    private function failThenSuccess(Collection $logins): int
    {
        $count = 0;
        foreach ($logins as $e) {
            $identityId = $this->identityId($e->account_id);
            if ($identityId === null || $e->user_login === null || $e->ip_hash === null) {
                continue;
            }

            $failures = Event::query()
                ->where('install_id', $e->install_id)
                ->where('event', 'login.failed')
                // A failure for a real account carries its login; the name typed (meta.username) is the
                // email address, masked, when the person signed in with that, so it alone misses those.
                ->where(fn ($q) => $q->where('user_login', $e->user_login)->orWhere('meta->username', $e->user_login))
                ->whereBetween('occurred_at', [$e->occurred_at->copy()->subMinutes(15), $e->occurred_at])
                ->count();
            if ($failures < 3 || $this->identityUsedIpBefore($identityId, $e)) {
                continue;
            }

            $this->raise('fail_then_success', $identityId, $e->install_id, 5, 'e'.$e->id,
                "{$failures} failed logins for {$e->user_login} in 15 minutes, then a success from a new address: ".$this->place($e).' at '.$this->at($e->occurred_at).'.',
                ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * ip_many_accounts: one address logs in as three or more people in 24 hours. Addresses in the
     * UAMS, VA, and ACH known networks (shared office NAT) are left out.
     */
    private function ipManyAccounts(Carbon $now): int
    {
        $count = 0;
        $dayAgo = $now->copy()->subDay();
        $hashes = DB::table('events')
            ->join('accounts', 'accounts.id', '=', 'events.account_id')
            ->where('events.event', 'login.success')
            ->where('events.occurred_at', '>=', $dayAgo)
            ->whereNotNull('events.ip_hash')
            ->whereNotIn('events.ip_class', self::SHARED_NETWORKS)
            ->groupBy('events.ip_hash')
            ->havingRaw('count(distinct accounts.identity_id) >= 3')
            ->pluck('events.ip_hash');

        foreach ($hashes as $hash) {
            $events = Event::query()->where('event', 'login.success')->where('ip_hash', $hash)->where('occurred_at', '>=', $dayAgo)->whereNotNull('account_id')->orderBy('occurred_at')->get();
            $this->loadIdentities($events->pluck('account_id')->all());
            $people = $events->map(fn (Event $e): ?int => $this->identityId($e->account_id))->filter()->unique()->values();
            $names = Identity::query()->whereIn('id', $people)->get()->map(fn (Identity $i): string => $i->label())->sort()->implode(', ');
            $first = $events->first();
            $last = $events->last();
            // The hash came from these events, so there are always some.
            // @pest-mutate-ignore: BooleanOrToBooleanAnd
            if ($first === null || $last === null) {
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            foreach ($people as $identityId) {
                // The identity id is already an integer; the cast is for the type.
                // @pest-mutate-ignore: RemoveIntegerCast
                $this->raise('ip_many_accounts', (int) $identityId, null, 4, 'h'.Value::string($hash).':'.$now->toDateString().':i'.$identityId,
                    'One address ('.$this->where($first->ip_class, $first->geo_city, $first->geo_region, Value::string($hash)).') logged in as '.$people->count().' people in 24 hours: '.$names.'.',
                    ['events' => $events->pluck('id')->values()->all()], $last->occurred_at);
                $count++;
            }
        }

        return $count;
    }

    /**
     * app_password_new_ip: an application password used from an address the person never used before.
     */
    private function appPasswordNewIp(): int
    {
        $count = 0;
        $uses = $this->fresh(Event::query()->where('event', 'app_password.used'))->whereNotNull('account_id')->whereNotNull('ip_hash')->orderBy('occurred_at')->get();
        $this->loadIdentities($uses->pluck('account_id')->all());

        foreach ($uses->uniqueStrict(fn (Event $e): array => [$e->account_id, $e->ip_hash]) as $e) {
            $identityId = $this->identityId($e->account_id);
            if ($identityId === null || $this->identityUsedIpBefore($identityId, $e)) {
                continue;
            }

            $this->raise('app_password_new_ip', $identityId, $e->install_id, 4, 'a'.$e->account_id.':'.$e->ip_hash,
                'Application password "'.($e->object_label ?? 'unnamed').'" used from a new address: '.$this->place($e).' at '.$this->at($e->occurred_at).'.',
                ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * address_known_elsewhere: a login or application password use from an address the person used
     * before only on other installs (decision 153). History from any install still makes an address
     * known to the other rules, so one install can vouch for an address on another; this keeps that
     * borrowed trust visible, at a weight below the Alerts section. It still counts toward the
     * person's score, so several in a week can reach the score alert. Shared networks are skipped.
     */
    private function addressKnownElsewhere(): int
    {
        $count = 0;
        $uses = $this->fresh(Event::query()->whereIn('event', ['login.success', 'app_password.used']))
            ->whereNotNull('account_id')->whereNotNull('ip_hash')->whereNotIn('ip_class', self::SHARED_NETWORKS)
            ->orderBy('occurred_at')->get();
        $this->loadIdentities($uses->pluck('account_id')->all());

        foreach ($uses->uniqueStrict(fn (Event $e): array => [$e->install_id, $this->identityId($e->account_id), $e->ip_hash]) as $e) {
            $identityId = $this->identityId($e->account_id);
            if ($identityId === null) {
                continue;
            }

            $earlier = $this->addressHistory($identityId, $e);
            if ((clone $earlier)->where('install_id', $e->install_id)->exists() || ! $earlier->exists()) {
                continue;
            }

            $this->raise('address_known_elsewhere', $identityId, $e->install_id, 2, 'i'.$identityId.':'.$e->install_id.':'.$e->ip_hash,
                'Address seen before on other installs, with no earlier use on record for this one: '.$this->place($e).' at '.$this->at($e->occurred_at).'.',
                ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * broad_admin (inventory): administrator on five or more sites, or a super admin.
     */
    private function broadAdmin(Carbon $now): int
    {
        $count = 0;
        $accounts = Account::query()->whereNull('deleted_in_wp_at')->whereNotNull('identity_id')->get(['identity_id', 'roles_by_blog', 'is_super_admin']);

        foreach ($accounts->groupBy('identity_id') as $identityId => $group) {
            $adminSites = $group->sum(fn (Account $a) => collect($a->roles_by_blog ?? [])->filter(fn ($r): bool => in_array('administrator', $r, true))->count());
            $super = $group->contains(fn (Account $a) => $a->is_super_admin);
            if ($adminSites < 5 && ! $super) {
                continue;
            }

            $this->raise('broad_admin', Value::int($identityId), null, 2, 'i'.$identityId,
                trim(($super ? 'Super admin. ' : '').($adminSites > 0 ? 'Administrator on '.$adminSites.' '.Str::plural('site', $adminSites).'.' : '')),
                ['admin_sites' => $adminSites, 'super_admin' => $super], $now);
            $count++;
        }

        return $count;
    }

    /**
     * privilege_escalation: a role raised to administrator, an account created as one, or super admin granted.
     */
    private function privilegeEscalation(): int
    {
        $count = 0;
        $events = $this->fresh(Event::query()->with(['install', 'site'])->whereIn('event', ['user.created', 'user.role_changed', 'superadmin.granted', 'user.added_to_site']))
            ->whereNotNull('account_id')
            ->get();
        $this->loadIdentities($events->pluck('account_id')->all());

        foreach ($events as $e) {
            $identityId = $this->identityId($e->account_id);
            $meta = $e->meta ?? [];
            $raised = match ($e->event) {
                'superadmin.granted' => 'super admin',
                'user.created' => in_array('administrator', $e->roles ?? [], true) ? 'administrator' : null,
                'user.role_changed' => in_array('administrator', (array) ($meta['to'] ?? []), true) && ! in_array('administrator', (array) ($meta['from'] ?? []), true) ? 'administrator' : null,
                'user.added_to_site' => ($meta['role'] ?? null) === 'administrator' ? 'administrator' : null,
                default => null,
            };
            if ($identityId === null || $raised === null) {
                continue;
            }

            $by = $this->actorLabel($e);
            $this->raise('privilege_escalation', $identityId, $e->install_id, 6, 'e'.$e->id,
                ($e->user_login ?? 'An account').' was '.($e->event === 'user.created' ? 'created as ' : 'made ').$raised.' on '.$e->install->name.($e->install->is_multisite ? ' ('.$e->site->label().')' : '').' at '.$this->at($e->occurred_at).($by ? ' by '.$by : '').'.',
                ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * platform_change: a plugin or theme installed, a file edited, or Roll Call's own event classes switched
     * on or off, by someone not marked Web Services.
     */
    private function platformChange(): int
    {
        $count = 0;
        $events = $this->fresh(Event::query()->with('install')->whereIn('event', ['plugin.installed', 'theme.installed', 'file.edited', 'rollcall.classes_changed']))->get();
        $this->loadIdentities($events->pluck('account_id')->filter()->all());
        $webServices = Identity::query()->where('is_web_services', true)->pluck('id')->flip();

        foreach ($events as $e) {
            $identityId = $e->account_id ? ($this->identityOf[$e->account_id] ?? null) : null;
            if ($identityId !== null && isset($webServices[$identityId])) {
                continue;
            }

            $what = match ($e->event) {
                'file.edited' => 'edited '.($e->object_label ?? 'a file'),
                'theme.installed' => 'installed the theme '.($e->object_label ?? ''),
                'rollcall.classes_changed' => 'changed which Roll Call event classes are off, from '
                    .(implode(', ', array_filter((array) ($e->meta['from'] ?? []), is_string(...))) ?: 'none')
                    .' to '.(implode(', ', array_filter((array) ($e->meta['to'] ?? []), is_string(...))) ?: 'none'),
                default => 'installed the plugin '.($e->object_label ?? ''),
            };
            $this->raise('platform_change', $identityId, $e->install_id, 5, 'e'.$e->id,
                ($e->user_login ?? 'Someone (no WordPress user)').' '.trim($what).' on '.$e->install->name.' at '.$this->at($e->occurred_at).'.',
                ['events' => [$e->id]], $e->occurred_at);
            $count++;
        }

        return $count;
    }

    /**
     * install_silent: no health ping for 15 minutes. One signal per silence (keyed on the last ping).
     */
    private function installSilent(Carbon $now): int
    {
        $count = 0;
        // Installs that never reported are red on Site health but raise nothing: they are still being set up.
        foreach (Install::query()->active()->whereNotNull('last_ping_at')->get() as $install) {
            if (! $install->isSilent()) {
                continue;
            }

            $last = $install->last_ping_at;
            // The query keeps only installs that have pinged.
            // @pest-mutate-ignore: RemoveNullSafeOperator
            $this->raise('install_silent', null, $install->id, 5, 'n'.$install->id.':'.$last?->getTimestamp(),
                $install->name.' has sent no health ping since '.($last ? $this->at($last) : 'it was registered').($install->last_error ? '. Last error: '.mb_substr($install->last_error, 0, 200) : '').'.',
                ['install' => $install->id], $now);
            $count++;
        }

        return $count;
    }

    /**
     * failed_login_burst: more than 50 failed logins in 10 minutes from one address.
     *
     * A long burst raises one signal for each ten-minute bucket it fills a window in, seen when
     * that window filled and on its install. The evidence and context of each describe the whole
     * burst. A run reads no events from further back than its start, however long a burst has
     * lasted. One that began before that is carried on from the start an earlier run recorded,
     * and the database counts it from there. With no such record, a signal keeps what it said
     * while more was in view, and a new one says its figures are the least there were.
     */
    private function failedLoginBurst(Carbon $since): int
    {
        $count = 0;
        $limit = Value::int(config('rollcall.signals.failed_burst_count'));
        $minutes = Value::int(config('rollcall.signals.failed_burst_minutes'));
        $readFrom = $this->backfill ? $this->from : $since;

        // Only addresses with a new failure, and enough failures in the lookback window to matter.
        $candidates = $this->fresh(Event::query()->where('event', 'login.failed'))->whereNotNull('ip_hash')->distinct()->pluck('ip_hash');
        $busy = $candidates->isEmpty() ? collect() : DB::table('events')->where('event', 'login.failed')->where('occurred_at', '>=', $readFrom)
            ->whereIn('ip_hash', $candidates)->groupBy('ip_hash')->havingRaw('count(*) > ?', [$limit])->pluck('ip_hash');

        foreach ($busy as $hash) {
            // The rows already count from zero; this says so for the type.
            // @pest-mutate-ignore: UnwrapArrayValues
            $events = array_values(Event::query()->where('event', 'login.failed')->where('ip_hash', $hash)->where('occurred_at', '>=', $readFrom)
                ->orderBy('occurred_at')->get(['id', 'install_id', 'ip_class', 'geo_city', 'geo_region', 'occurred_at'])->all());

            foreach ($this->bursts($events, $limit, $minutes) as [$start, $end, $windows]) {
                $first = $events[$start];
                $last = $events[$end]->occurred_at;
                // Failures just before the read, close enough to share a window with the first one read.
                $cut = Event::query()->where('event', 'login.failed')->where('ip_hash', $hash)->where('occurred_at', '<', $readFrom)
                    ->where('occurred_at', '>=', $first->occurred_at->copy()->subMinutes($minutes))->exists();
                $earlier = $cut ? $this->earlierBurst(Value::string($hash), $first->occurred_at) : null;
                $started = $earlier === null ? $first->occurred_at : Carbon::parse(Value::string($earlier['started_at']));
                $partial = $earlier === null ? $cut : isset($earlier['partial']);

                // Counted by the database, so a run's memory does not grow with the length of an attack.
                $whole = Event::query()->where('event', 'login.failed')->where('ip_hash', $hash)->whereBetween('occurred_at', [$started, $last]);
                $totals = (array) (clone $whole)->toBase()->selectRaw("count(*) as failures, count(distinct nullif(meta->>'username', '')) as usernames")->first();
                $installs = (clone $whole)->toBase()->groupBy('install_id')->orderByRaw('min(occurred_at), min(id)')->pluck('install_id')->all();
                $failures = Value::int($totals['failures']);
                $usernames = Value::int($totals['usernames']);

                $seconds = $last->getTimestamp() - $started->getTimestamp();
                // A burst that fits one window is "in" it; a longer one is "over" its own length.
                // A whole number of minutes prints and pluralizes the same as a float; the cast says which.
                // @pest-mutate-ignore: RemoveIntegerCast
                [$word, $length] = $seconds > $minutes * 60 ? ['over', (int) ceil($seconds / 60)] : ['in', $minutes];
                $evidence = ($partial ? 'At least ' : '').$failures.' '.Str::plural('failed login', $failures).' '.$word.' '.$length.' '.Str::plural('minute', $length)
                    .' from one address ('.$this->where($first->ip_class, $first->geo_city, $first->geo_region, Value::string($hash)).'), trying '
                    .($partial ? 'at least ' : '').$usernames.' '.Str::plural('username', $usernames).($partial ? ', under way by ' : ', starting ').$this->at($started).'.';
                $context = [
                    'first_event' => $earlier['first_event'] ?? $first->id, 'installs' => $installs,
                    'started_at' => $started->toIso8601ZuluString(), 'ended_at' => $last->toIso8601ZuluString(),
                ] + ($partial ? ['partial' => true] : []);

                foreach ($windows as [$opened, $filled]) {
                    $bucket = intdiv($events[$opened]->occurred_at->getTimestamp(), $minutes * 60);
                    $this->raise('failed_login_burst', null, $events[$opened]->install_id, 5, 'h'.Value::string($hash).':'.$bucket, $evidence, $context, $events[$filled]->occurred_at, keepDetail: $cut && $earlier === null);
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * What an earlier run recorded of the burst from this address that was still going at $at and
     * began before it: of several, the one that saw furthest back.
     *
     * @return array<array-key, mixed>|null
     */
    private function earlierBurst(string $hash, Carbon $at): ?array
    {
        // Both ends are written in one UTC form, so as text they sort as they happened.
        $at = $at->toIso8601ZuluString();

        return Signal::query()->where('kind', 'failed_login_burst')->where('fingerprint', 'like', 'h'.$hash.':%')
            ->where('context->started_at', '<', $at)->where('context->ended_at', '>=', $at)
            ->orderBy('context->started_at')->first()?->context;
    }

    /**
     * Splits one address's failures into bursts. A window is the failures within $minutes of one
     * of them; a burst is a run of overlapping windows that each hold more than $limit.
     *
     * Each burst is also counted again in consecutive windows, each starting after the one before:
     * those decide its signals.
     *
     * @param  list<Event>  $events  oldest first
     * @return list<array{int, int, list<array{int, int}>}> index of the first and last event, and
     *                                                      of those of each consecutive window
     */
    private function bursts(array $events, int $limit, int $minutes): array
    {
        $bursts = [];
        $open = null;
        $start = 0;
        $uncounted = $start;
        $total = count($events);

        for ($end = 0; $end < $total; $end++) {
            while ($events[$start]->occurred_at->lt($events[$end]->occurred_at->copy()->subMinutes($minutes))) {
                $start++;
            }

            if ($end - $start + 1 <= $limit) {
                continue;
            }

            if ($open !== null && $start <= $open[1]) {
                $open = [$open[0], $end, $open[2]];
            } else {
                if ($open !== null) {
                    $bursts[] = $open;
                }

                $open = [$start, $end, []];
            }

            $opened = max($start, $uncounted);
            if ($end - $opened + 1 > $limit) {
                $open = [$open[0], $open[1], [...$open[2], [$opened, $end]]];
                $uncounted = $end + 1;
            }
        }

        if ($open !== null) {
            $bursts[] = $open;
        }

        return $bursts;
    }

    /**
     * Limits a query to the events this run should check.
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    private function fresh(Builder $query): Builder
    {
        return $this->backfill
            ? $query->where('occurred_at', '>=', $this->from)
            : $query->where('received_at', '>=', $this->from);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  bool  $keepDetail  leave an existing signal's evidence and context as they are
     */
    // A default has no line a test covers, so a run cannot reach it; SignalEngineTest asserts it.
    // @pest-mutate-ignore: FalseToTrue
    private function raise(string $kind, ?int $identityId, ?int $installId, int $weight, string $fingerprint, string $evidence, array $context, Carbon $seenAt, bool $keepDetail = false): Signal
    {
        $signal = Signal::query()->firstOrNew(['kind' => $kind, 'fingerprint' => mb_substr($fingerprint, 0, 128)]);
        $isNew = ! $signal->exists;

        if ($isNew) {
            $signal->forceFill(['identity_id' => $identityId, 'install_id' => $installId, 'first_seen_at' => $seenAt, 'last_seen_at' => $seenAt, 'backfill' => $this->backfill]);
        } elseif ($signal->last_seen_at->lt($seenAt)) {
            $signal->last_seen_at = $seenAt;
        }

        if ($isNew || ! $keepDetail) {
            $signal->forceFill(['evidence' => mb_substr($evidence, 0, 2000), 'context' => $context]);
        }

        $signal->forceFill(['weight' => $weight])->save();

        if ($isNew) {
            $this->created[] = $signal;
        }

        return $signal;
    }

    /**
     * @param  array<array-key, mixed>  $accountIds  account ids, with nulls
     */
    private function loadIdentities(array $accountIds): void
    {
        // These only spare the query repeats and blanks: what is loaded is the same without them.
        // @pest-mutate-ignore: UnwrapArrayFilter, UnwrapArrayMap, UnwrapArrayUnique
        $missing = array_diff(array_unique(array_map(Value::int(...), array_filter($accountIds))), array_keys($this->identityOf));
        if ($missing === []) {
            return;
        }

        foreach (Account::query()->whereIn('id', $missing)->pluck('identity_id', 'id') as $accountId => $identityId) {
            $this->identityOf[Value::int($accountId)] = $identityId === null ? null : Value::int($identityId);
        }
    }

    private function identityId(?int $accountId): ?int
    {
        return $accountId === null ? null : ($this->identityOf[$accountId] ?? null);
    }

    /**
     * @param  Collection<int, Event>  $events
     * @return Collection<int, Collection<int, Event>>
     */
    private function byIdentity(Collection $events): Collection
    {
        // The filter below leaves no event without a person, so the fallback is never used.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        $person = fn (Event $e): int => $this->identityId($e->account_id) ?? 0;

        return $events->filter(fn (Event $e): bool => $this->identityId($e->account_id) !== null)
            ->groupBy($person)
            ->map(fn (Collection $group) => $group->sortBy('occurred_at')->values());
    }

    /**
     * @return Builder<Event>
     */
    private function identityLogins(int $identityId): Builder
    {
        return $this->onTime(Event::query()
            ->where('event', 'login.success')
            ->whereIn('account_id', Account::query()->select('id')->where('identity_id', $identityId)));
    }

    /**
     * Only events whose batch reached the hub within `history_max_delay_hours` of their stated time
     * count as a person's history. An install can stamp an event with any past time, and a login
     * placed before everything else the person did is judged against nothing, then makes its address,
     * network, place and hours look familiar on every install the person uses. The batch's arrival
     * time is used, not the event's own `received_at`, which is when the hub processed it, so a stalled
     * queue on the hub does not make an agent's on-time events late. A late event is still checked
     * itself; it only stops vouching for later ones.
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    private function onTime(Builder $query): Builder
    {
        $hours = Value::int(config('rollcall.signals.history_max_delay_hours'));

        return $query->whereExists(fn (QueryBuilder $batch): QueryBuilder => $batch->selectRaw('1')->from('batches')
            ->whereColumn('batches.id', 'events.batch_id')
            ->whereRaw('batches.received_at <= events.occurred_at + make_interval(hours => ?)', [$hours]));
    }

    /**
     * Whether the person signed in from this event's address at any earlier time, by login or by
     * application password, delivered on time (onTime()). Nothing else counts: a failed login or a
     * reset request proves nothing, and some requests record activity for a person without a login.
     */
    private function identityUsedIpBefore(int $identityId, Event $e): bool
    {
        return $this->addressHistory($identityId, $e)->exists();
    }

    /**
     * The person's earlier on-time logins and application password uses from this event's address,
     * on any install.
     *
     * @return Builder<Event>
     */
    private function addressHistory(int $identityId, Event $e): Builder
    {
        return $this->onTime(Event::query()
            ->whereIn('account_id', Account::query()->select('id')->where('identity_id', $identityId))
            ->whereIn('event', ['login.success', 'app_password.used'])
            ->where('ip_hash', $e->ip_hash)
            ->where('occurred_at', '<', $e->occurred_at));
    }

    private function previousLocatedLogin(int $identityId, Event $login): ?Event
    {
        return $this->identityLogins($identityId)
            ->where('occurred_at', '<', $login->occurred_at)
            ->whereNotNull('geo_city')
            ->whereNotNull('geo_lat')
            ->whereNotNull('geo_lon')
            ->orderByDesc('occurred_at')
            ->first();
    }

    /**
     * With three weeks or more of history, an hour counts as normal for a person when at least
     * three of their earlier logins (and 10 percent of them) fell within an hour of it on the same
     * kind of day (weekday or weekend).
     */
    private function hourIsNormalFor(int $identityId, Event $e, Carbon $local): bool
    {
        $tz = Value::string(config('rollcall.display_timezone'));
        $history = $this->identityLogins($identityId)->where('occurred_at', '<', $e->occurred_at)->pluck('occurred_at');
        // Fewer than three logins can never reach three similar ones below; this only saves the work.
        // @pest-mutate-ignore: DecrementInteger
        if ($history->count() < 3) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return false;
        }

        $oldest = Carbon::parse(Value::string($history->min()));
        // The oldest login is before this one, so the signed difference is the same.
        // @pest-mutate-ignore: TrueToFalse
        if ($oldest->diffInDays($e->occurred_at, true) < Value::int(config('rollcall.signals.learned_window_days'))) {
            return false;
        }

        $similar = $history->filter(function ($at) use ($tz, $local): bool {
            $l = Carbon::parse(Value::string($at))->setTimezone($tz);

            return $l->isWeekend() === $local->isWeekend() && abs($l->hour - $local->hour) <= 1;
        })->count();

        return $similar >= 3 && $similar >= 0.1 * $history->count();
    }

    private function actorLabel(Event $e): ?string
    {
        if ($e->actor_id === null) {
            // No account has a null user number, so the query would find none: this only saves it.
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        return Value::nullableString(Account::query()->where('install_id', $e->install_id)->where('wp_user_id', $e->actor_id)->value('user_login'));
    }

    private function place(Event $e): string
    {
        return $this->where($e->ip_class, $e->geo_city, $e->geo_region, $e->ip_hash);
    }

    private function where(?string $class, ?string $city, ?string $region, ?string $hash): string
    {
        $parts = [$class ?? 'unknown'];
        if ($city !== null) {
            $parts[] = $city.($region ? ' '.$region : '');
        }

        if ($hash !== null) {
            $parts[] = 'address '.substr($hash, 0, 8);
        }

        return implode(', ', $parts);
    }

    private function at(Carbon $at): string
    {
        return $at->copy()->setTimezone(Value::string(config('rollcall.display_timezone')))->format('M j g:i a');
    }

    private function duration(float $hours): string
    {
        // A rounded float prints and counts as the integer does.
        // @pest-mutate-ignore: RemoveIntegerCast
        $minutes = max(1, (int) round($hours * 60));

        return $hours < 1 ? $minutes.' '.Str::plural('minute', $minutes) : number_format($hours, 1).' hours';
    }

    public function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        // The square root never passes 1, so a higher ceiling changes nothing.
        // @pest-mutate-ignore: IncrementFloat
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    /**
     * Score per identity: open signals seen in the scoring window.
     *
     * @param  array<array-key, mixed>  $identityIds
     * @return array<int, int>
     */
    public static function scores(array $identityIds): array
    {
        if ($identityIds === []) {
            // The query below finds nothing for an empty list; this only saves it.
            // @pest-mutate-ignore: RemoveEarlyReturn
            return [];
        }

        // The query reads a repeated id the same.
        // @pest-mutate-ignore: UnwrapArrayUnique
        $ids = array_unique(array_map(Value::int(...), $identityIds));

        $totals = Signal::query()->open()->recent()
            ->whereIn('identity_id', $ids)
            ->groupBy('identity_id')
            ->select('identity_id', DB::raw('sum(weight) as score'))
            ->pluck('score', 'identity_id');

        $scores = [];
        foreach ($totals as $identityId => $score) {
            $scores[Value::int($identityId)] = Value::int($score);
        }

        return $scores;
    }
}
