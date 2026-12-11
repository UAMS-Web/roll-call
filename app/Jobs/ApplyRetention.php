<?php

namespace App\Jobs;

use App\Models\DashboardAudit;
use App\Services\AlertDispatcher;
use App\Support\Value;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The only code that removes or rewrites event rows (SPEC section 5):
 * authentication and identity events after 2 years, other events after 180 days, raw IPs after
 * 30 days (the salted hash stays), ended sessions after 1 year, health pings and activity samples
 * after 30 days, what a batch that was never processed holds after 30 days, and batch rows no event
 * points at any more.
 *
 * Each chunk runs in its own transaction with rollcall.retention = 'on' set locally, which is the
 * only thing the append-only trigger lets through.
 */
class ApplyRetention implements ShouldQueue
{
    use Queueable;

    // A property default has no line the coverage driver records; JobsTest asserts the value.
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    public int $timeout = 3600;

    public function __construct(public bool $dryRun = false) {}

    /**
     * @return array<string, int>
     */
    public function handle(): array
    {
        // The config file always gives an array; the cast is for the type.
        // @pest-mutate-ignore: RemoveArrayCast
        $days = (array) config('rollcall.retention');
        $now = now();
        $cut = fn (string $key): Carbon => $now->copy()->subDays(Value::int($days[$key]));

        $counts = [
            'authentication_identity_events' => $this->chunked(
                "delete from events where id in (select id from events where event_class in ('authentication', 'identity') and occurred_at < ? limit %d)",
                "select count(*) from events where event_class in ('authentication', 'identity') and occurred_at < ?",
                [$cut('authentication_identity_events')],
            ),
            'other_events' => $this->chunked(
                "delete from events where id in (select id from events where event_class not in ('authentication', 'identity') and occurred_at < ? limit %d)",
                "select count(*) from events where event_class not in ('authentication', 'identity') and occurred_at < ?",
                [$cut('other_events')],
            ),
            'event_raw_ips' => $this->chunked(
                'update events set ip = null where id in (select id from events where ip is not null and occurred_at < ? limit %d)',
                'select count(*) from events where ip is not null and occurred_at < ?',
                [$cut('raw_ips')],
            ),
            'session_raw_ips' => $this->chunked(
                'update sessions set ip = null where id in (select id from sessions where ip is not null and first_seen_at < ? limit %d)',
                'select count(*) from sessions where ip is not null and first_seen_at < ?',
                [$cut('raw_ips')],
            ),
            'sessions' => $this->chunked(
                'delete from sessions where id in (select id from sessions where ended_at is not null and ended_at < ? limit %d)',
                'select count(*) from sessions where ended_at is not null and ended_at < ?',
                [$cut('sessions')],
            ),
            'failed_batch_payloads' => $this->chunked(
                "update batches set payload = null, status = 'failed', error = coalesce(error, 'Never processed') where id in (select id from batches where payload is not null and received_at < ? limit %d)",
                'select count(*) from batches where payload is not null and received_at < ?',
                [$cut('raw_ips')],
            ),
            'health_pings' => $this->chunked(
                'delete from health_pings where id in (select id from health_pings where received_at < ? limit %d)',
                'select count(*) from health_pings where received_at < ?',
                [$cut('health_pings')],
            ),
            'activity_samples' => $this->chunked(
                'delete from activity_samples where id in (select id from activity_samples where sampled_at < ? limit %d)',
                'select count(*) from activity_samples where sampled_at < ?',
                [$cut('activity_samples')],
            ),
            'batches' => $this->chunked(
                'delete from batches where id in (select b.id from batches b where b.received_at < ? and b.status <> ? and not exists (select 1 from events e where e.batch_id = b.id) limit %d)',
                'select count(*) from batches b where b.received_at < ? and b.status <> ? and not exists (select 1 from events e where e.batch_id = b.id)',
                [$cut('other_events'), 'pending'],
            ),
        ];

        if (! $this->dryRun) {
            $this->warnOfErasure($counts['failed_batch_payloads']);
            DashboardAudit::create([
                // Both columns default to null.
                // @pest-mutate-ignore: RemoveArrayItem
                'user_id' => null,
                'action' => 'retention',
                // As above.
                // @pest-mutate-ignore: RemoveArrayItem
                'target' => null,
                'detail' => $counts,
                'occurred_at' => now(),
            ]);
            Log::info('Roll Call retention applied', $counts);
        }

        return $counts;
    }

    /**
     * What a batch held was the only copy, so somebody should know that it is gone.
     */
    private function warnOfErasure(int $batches): void
    {
        if ($batches === 0) {
            return;
        }

        app(AlertDispatcher::class)->warn('batches-erased:'.now()->toDateString(), 'Unprocessed data was erased',
            'Roll Call accepted '.$batches.' '.Str::plural('batch', $batches).' of site data more than '.Value::int(config('rollcall.retention.raw_ips')).' days ago and never managed to process '.($batches === 1 ? 'it' : 'them').'. The retention rules have now erased the contents, because they hold raw IP addresses. That activity is missing from the hub for good.');
    }

    /**
     * The table owner's connection: the only login allowed to change or delete events.
     */
    private function db(): Connection
    {
        return DB::connection(Value::string(config('rollcall.owner_connection')));
    }

    /**
     * Runs $sql (with a %d chunk size) until it touches no rows, or only counts in a dry run.
     *
     * @param  list<mixed>  $bindings
     */
    private function chunked(string $sql, string $countSql, array $bindings): int
    {
        if ($this->dryRun) {
            return Value::int(data_get($this->db()->selectOne($countSql, $bindings), 'count'));
        }

        $chunk = Value::int(config('rollcall.retention.chunk', 5000));
        $total = 0;

        do {
            $db = $this->db();
            $affected = $db->transaction(function () use ($db, $sql, $chunk, $bindings): int {
                $db->statement("select set_config('rollcall.retention', 'on', true)");

                $affected = $db->affectingStatement(sprintf($sql, $chunk), $bindings);
                // Switch it off again in case this runs inside a larger transaction. On an error the
                // rollback undoes the setting by itself.
                $db->statement("select set_config('rollcall.retention', 'off', true)");

                return $affected;
            });
            $total += $affected;
        } while ($affected === $chunk);

        return $total;
    }
}
