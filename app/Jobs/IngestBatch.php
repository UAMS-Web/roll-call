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
 * Turns an accepted events batch into event rows, accounts, and identities.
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
            $rows = [];
            $described = [];
            $sessionLinks = [];
            $logouts = [];

            foreach ($events as $position => $e) {
                $blogId = Value::int($e['blog_id']);
                $site = $sites[$blogId] ??= $install->site($blogId);
                $occurred = Carbon::parse($e['occurred_at'])->utc();
                $name = Value::string($e['event']);

                $meta = $scrubber->meta(is_array($e['meta'] ?? null) ? $e['meta'] : [], $forbidden);

                $login = $scrubber->text($e['user_login'] ?? null);
                $account = null;
                if (! empty($e['user_id'])) {
                    $account = $accounts->resolve($install, Value::int($e['user_id']), $login, $e['user_email_hash'] ?? null);
                    $this->applyToAccount($account, $name, $blogId, $e, $occurred);
                }

                $ip = $e['ip'] ?? null;
                $ua = isset($e['user_agent']) ? mb_substr(Value::string($e['user_agent']), 0, 512) : null;
                $parsed = $uas->parse($ua);
                // The key for no address only has to differ from every address, as any string that is none does.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $address = $ip ?? '';

                $rows[] = EventDigest::seal([
                    'event_uuid' => strtolower(Value::string($e['event_id'])),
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
                    $sessionLinks[strtolower(Value::string($e['event_id']))] = $meta['session'];
                }

                if ($name === 'logout' && is_string($meta['session'] ?? null)) {
                    $logouts[] = $meta['session'];
                }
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
                'row_index' => $index,
                'events_digest' => EventDigest::batchDigest($index),
                'event_count' => count($index),
            ])->save();
        });
    }

    public function failed(Throwable $e): void
    {
        // Only the exception class and SQL state: a database error message can quote event values.
        // The payload stays so the batch can be re-run after a fix; retention clears it after 30 days.
        Batch::query()->whereKey($this->batchId)->update([
            'status' => 'failed',
            'error' => $e::class.($e instanceof QueryException ? ' (SQLSTATE '.$e->getCode().')' : ''),
        ]);
    }

    /**
     * @param  EventRow  $e
     */
    private function applyToAccount(Account $account, string $name, int $blogId, array $e, Carbon $occurred): void
    {
        $changes = [];

        if ($name === 'login.success' && ($account->last_login_at === null || $account->last_login_at->lt($occurred))) {
            $changes['last_login_at'] = $occurred;
        }

        if (isset($e['roles']) && is_array($e['roles']) && ! in_array($name, [
            'user.deleted',
            // The removal below starts from the stored roles again, so what is set here for it is replaced.
            // @pest-mutate-ignore: RemoveArrayItem
            'user.removed_from_site',
        ], true)) {
            $roles = $account->roles_by_blog ?? [];
            $reported = array_values($e['roles']);
            // This only skips setting what is already there: setting it again leaves the model clean.
            // @pest-mutate-ignore: CoalesceRemoveLeft
            if (($roles[$blogId] ?? null) !== $reported) {
                $roles[$blogId] = $reported;
                $changes['roles_by_blog'] = $roles;
            }
        }

        if ($name === 'user.removed_from_site') {
            $roles = $account->roles_by_blog ?? [];
            unset($roles[$blogId]);
            $changes['roles_by_blog'] = $roles;
        }

        if ($name === 'user.deleted') {
            $changes['deleted_in_wp_at'] = $occurred;
        }

        if ($name === 'superadmin.granted') {
            $changes['is_super_admin'] = true;
        } elseif ($name === 'superadmin.revoked') {
            $changes['is_super_admin'] = false;
        }

        if ($changes !== []) {
            $account->forceFill($changes)->save();
        }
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
