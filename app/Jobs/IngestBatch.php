<?php

namespace App\Jobs;

use App\Ingest\Rules;
use App\Ingest\Scrubber;
use App\Models\Account;
use App\Models\Batch;
use App\Models\Event;
use App\Models\Install;
use App\Models\Session;
use App\Models\Site;
use App\Services\AccountResolver;
use App\Services\IpClassifier;
use App\Services\UserAgentParser;
use App\Support\EventDigest;
use App\Support\Value;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns an accepted events batch into event rows, accounts, and identities. An event stored before
 * changes no account when it arrives again, and one processed late does not set an account back.
 *
 * @phpstan-import-type EventRow from Rules
 * @phpstan-import-type EventsBody from Rules
 */
class IngestBatch implements ShouldQueue
{
    use Queueable;

    // A property default has no line the coverage driver records; JobsTest asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [
        // As above.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
        10,
        // As above.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
        60,
        // As above.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger, RemoveArrayItem
        300,
    ];

    public function __construct(public string $batchId) {}

    public function handle(IpClassifier $ips, UserAgentParser $uas, AccountResolver $accounts): void
    {
        $batch = Batch::query()->with('install')->find($this->batchId);

        if ($batch === null || $batch->status === 'processed' || $batch->payload === null) {
            return;
        }

        $install = $batch->install;
        /** @var EventsBody $payload Validated by Rules::events() before it was stored. */
        $payload = $batch->payload;
        $events = $payload['events'];
        // Processed oldest first; the key stays the event's position in the batch as sent (part of its row hash).
        uasort($events, fn (array $a, array $b): int => Carbon::parse($a['occurred_at'])->getPreciseTimestamp() <=> Carbon::parse($b['occurred_at'])->getPreciseTimestamp());
        $forbidden = array_flip(Value::strings(config('rollcall.ingest.forbidden_meta_keys')));
        /** @var array<int, Site> $sites */
        $sites = [];
        $now = now();

        $scrubber = new Scrubber;

        DB::transaction(function () use ($batch, $install, $events, $forbidden, $scrubber, &$sites, $now, $ips, $uas, $accounts): void {
            // Serializes what writes to one install's accounts, so two batches cannot both find an
            // event new. Not a plain "for update", which would block the key check of every row
            // inserted for this install.
            Install::query()->whereKey($install->id)->lock('for no key update')->first();

            // The batch may be on the queue twice, and the other run may have finished while this one waited.
            if (Batch::query()->unprocessed()->whereKey($batch->id)->doesntExist()) {
                return;
            }

            $stored = Event::query()
                ->where('install_id', $install->id)
                ->whereIn('event_uuid', array_map(fn (array $e): string => Value::string($e['event_id']), $events))
                ->pluck('event_uuid')
                ->flip()
                ->all();
            // No event happened after it arrived. Left as sent, one from an agent whose clock runs
            // ahead would keep every later one from changing the account, top the feed, and outlast retention.
            $arrived = $batch->received_at->copy()->endOfSecond();

            // Saved once each after the loop: every event with roles moves a time on the account.
            $touched = [];
            $rows = [];
            $described = [];
            $sessionLinks = [];
            $logouts = [];

            foreach ($events as $position => $e) {
                $blogId = Value::int($e['blog_id']);
                $site = $sites[$blogId] ??= $install->site($blogId);
                // Stored no later than the batch arrived: a time ahead of that would sit at the top of the
                // activity feed and keep its raw address past the 30 days retention allows.
                $occurred = Carbon::parse($e['occurred_at'])->utc()->min($arrived)->copy();
                $name = Value::string($e['event']);
                $uuid = strtolower(Value::string($e['event_id']));
                // Stored from an earlier batch, or listed earlier in this one.
                $repeated = isset($stored[$uuid]);
                // isset() reads any value but null as listed, false included.
                // @pest-mutate-ignore: TrueToFalse
                $stored[$uuid] = true;

                $meta = $scrubber->meta(is_array($e['meta'] ?? null) ? $e['meta'] : [], $forbidden);

                $login = $scrubber->text($e['user_login'] ?? null);
                // Masking can lengthen an address past what the column holds, and past what was validated.
                $login = $login === null ? null : mb_substr($login, 0, 60);
                $account = null;
                // The row of a repeated event is ignored below, so it must not reach an account either.
                if (! empty($e['user_id']) && ! $repeated) {
                    $account = $accounts->resolve($install, Value::int($e['user_id']), $login, $e['user_email_hash'] ?? null, $occurred);
                    $this->applyToAccount($account, $name, $blogId, $e, $occurred);
                    $touched[$account->id] = $account;
                }

                $ip = $e['ip'] ?? null;
                $ua = isset($e['user_agent']) ? mb_substr(Value::string($e['user_agent']), 0, 512) : null;
                $parsed = $uas->parse($ua);
                // The key for no address only has to differ from every address, as any string that is none does.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $address = $ip ?? '';

                $rows[] = EventDigest::seal([
                    'event_uuid' => $uuid,
                    'install_id' => $install->id,
                    'site_id' => $site->id,
                    'batch_id' => $batch->id,
                    'batch_position' => $position,
                    'account_id' => $account?->id,
                    'event' => $name,
                    'event_class' => Event::classFor($name),
                    'occurred_at' => $occurred->format('Y-m-d H:i:s.u'),
                    'received_at' => $now->format('Y-m-d H:i:s.u'),
                    'wp_user_id' => $e['user_id'] ?? null,
                    'user_login' => $login,
                    'user_email_hash' => $e['user_email_hash'] ?? null,
                    'roles' => json_encode(array_values(Value::array($e['roles'] ?? []))),
                    'ip' => $ip,
                    'user_agent' => $ua,
                    'ua_family' => $parsed['family'],
                    'ua_os' => $parsed['os'],
                    'request_id' => $e['request_id'] ?? null,
                    'actor_id' => $e['actor_id'] ?? null,
                    'object_type' => $e['object_type'] ?? null,
                    'object_id' => isset($e['object_id']) ? Value::string($e['object_id']) : null,
                    'object_label' => isset($e['object_label']) ? Str::limit(Value::string($scrubber->text(Value::string($e['object_label']))), 252) : null,
                    'meta' => $meta === [] ? null : json_encode($meta),
                ] + ($described[$address] ??= $ips->describe($ip)));

                if ($name === 'login.success' && is_string($meta['session'] ?? null)) {
                    $sessionLinks[$uuid] = $meta['session'];
                }

                if ($name === 'logout' && is_string($meta['session'] ?? null)) {
                    $logouts[] = $meta['session'];
                }
            }

            foreach ($touched as $changed) {
                $changed->save();
            }

            foreach (array_chunk($rows, 250) as $chunk) {
                Event::query()->insertOrIgnore($chunk);
            }

            $this->linkSessions($install, $sessionLinks);

            if ($logouts !== []) {
                // The census may have closed the session before this logout event arrived.
                Session::query()
                    ->where('install_id', $install->id)
                    ->whereIn('token_hash', $logouts)
                    ->whereNotNull('ended_at')
                    ->update(['end_reason' => 'logout']);
            }

            // Read back what was stored under this batch: an event already stored from an earlier batch
            // (same event_id) was ignored above and belongs to that batch's digest, not this one.
            $index = EventDigest::index($batch->id);

            $batch->forceFill([
                'status' => 'processed',
                'processed_at' => now(),
                'stripped_meta_keys' => $scrubber->changes,
                'payload' => null,
                'error' => null,
                'row_index' => $index,
                'events_digest' => EventDigest::batchDigest($index),
                'event_count' => count($index),
            ])->save();
        });
    }

    public function failed(Throwable $e): void
    {
        // Only the exception class and SQL state: a database error message can quote event values.
        // The payload stays so the batch can be run again, by RequeueBatches; retention clears it after 30 days.
        // One that another run has finished is left alone.
        Batch::query()->unprocessed()->whereKey($this->batchId)->update([
            'status' => 'failed',
            'error' => $e::class.($e instanceof QueryException ? ' (SQLSTATE '.$e->getCode().')' : ''),
        ]);
    }

    /**
     * Changes the account in memory; the caller saves it.
     *
     * @param  EventRow  $e
     */
    private function applyToAccount(Account $account, string $name, int $blogId, array $e, Carbon $occurred): void
    {
        $changes = [];

        if ($name === 'login.success' && ($account->last_login_at === null || $account->last_login_at->lt($occurred))) {
            $changes['last_login_at'] = $occurred;
        }

        $removed = $name === 'user.removed_from_site';
        $reportsRoles = $removed || ($name !== 'user.deleted' && isset($e['roles']) && is_array($e['roles']));

        if ($reportsRoles && ! $account->siteRolesNewerThan($blogId, $occurred)) {
            $roles = $account->roles_by_blog ?? [];
            if ($removed) {
                unset($roles[$blogId]);
            } else {
                $roles[$blogId] = array_values(Value::array($e['roles'] ?? []));
            }

            $changes['roles_by_blog'] = $roles;
            $changes['site_roles_as_of'] = [$blogId => $occurred->format('Y-m-d\TH:i:s.uP')] + ($account->site_roles_as_of ?? []);
        }

        // A roster that listed the account after the deletion, or a later deletion, stands.
        if ($name === 'user.deleted' && ! $account->roster_seen_at?->gt($occurred) && ! $account->deleted_in_wp_at?->gt($occurred)) {
            $changes['deleted_in_wp_at'] = $occurred;
        }

        if (in_array($name, ['superadmin.granted', 'superadmin.revoked'], true) && ! $account->super_admin_as_of?->gt($occurred)) {
            $changes['is_super_admin'] = $name === 'superadmin.granted';
            $changes['super_admin_as_of'] = $occurred;
        }

        $account->forceFill($changes);
    }

    /**
     * @param  array<string, string>  $links  event uuid => session token hash
     */
    private function linkSessions(Install $install, array $links): void
    {
        if ($links === []) {
            return;
        }

        $ids = Event::query()
            ->where('install_id', $install->id)
            ->whereIn('event_uuid', array_keys($links))
            ->pluck('id', 'event_uuid');

        foreach ($links as $uuid => $tokenHash) {
            if (isset($ids[$uuid])) {
                Session::query()
                    ->where('install_id', $install->id)
                    ->where('token_hash', $tokenHash)
                    ->whereNull('login_event_id')
                    ->update(['login_event_id' => $ids[$uuid]]);
            }
        }
    }
}
