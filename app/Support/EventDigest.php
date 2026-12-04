<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recomputable integrity digests for event rows (DECISIONS.md 152, docs/api.md "Integrity digests").
 *
 * Each event row gets a row hash at ingest: SHA-256 of one canonical JSON encoding of its stored fields.
 * The raw IP is left out because retention clears it after 30 days; its salted hash is in. Each events
 * batch gets an index (one entry per stored row: position, class, occurred_at, row hash) and a digest
 * over that index. Both are written once at ingest and can be recomputed from the database at any time.
 */
class EventDigest
{
    public const VERSION = 1;

    /** @var list<string> Columns covered by a row hash, in this order. Not `ip`, `id`, or `row_hash` itself. */
    public const FIELDS = [
        'install_id', 'batch_id', 'batch_position', 'event_uuid', 'site_id', 'account_id', 'event', 'event_class',
        'occurred_at', 'received_at', 'wp_user_id', 'user_login', 'user_email_hash', 'roles', 'ip_hash', 'ip_class',
        'user_agent', 'ua_family', 'ua_os', 'request_id', 'actor_id', 'object_type', 'object_id', 'object_label',
        'meta', 'geo_country', 'geo_region', 'geo_city', 'geo_lat', 'geo_lon', 'asn', 'asn_org',
    ];

    private const array INTEGERS = ['install_id', 'batch_position', 'site_id', 'account_id', 'wp_user_id', 'actor_id', 'asn'];

    private const array TIMES = ['occurred_at', 'received_at'];

    private const array JSON = ['roles', 'meta'];

    // numeric(8, 4) columns: kept as the exact four-decimal text the database stores.
    private const array DECIMALS = ['geo_lat', 'geo_lon'];

    /**
     * Prepares an event row for INSERT: puts coordinates in the form the column stores, then adds row_hash.
     * The row must already carry install_id, batch_id, and batch_position.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function seal(array $row): array
    {
        foreach (self::DECIMALS as $column) {
            if (isset($row[$column])) {
                $row[$column] = self::decimal($row[$column]);
            }
        }

        $row['row_hash'] = self::rowHash($row);

        return $row;
    }

    /**
     * @param  array<string, mixed>|object  $row  an insert row or a row read back from the events table
     */
    public static function rowHash(array|object $row): string
    {
        /** @var array<string, mixed> $fields A row's keys are its column names. */
        $fields = (array) $row;

        return hash('sha256', self::canonical($fields));
    }

    /**
     * The exact text a row hash is taken over. Values are normalized so a row reads back from the
     * database to the same text it had at insert (jsonb reorders keys, timestamps drop trailing zeros).
     *
     * @param  array<string, mixed>  $row
     */
    public static function canonical(array $row): string
    {
        $out = ['v' => self::VERSION];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            // The coverage driver records no line for this one, so a run cannot reach it; EventDigestTest pins the text.
            // @pest-mutate-ignore: TrueToFalse
            $out[$field] = match (true) {
                $value === null => null,
                in_array($field, self::INTEGERS, true) => Value::int($value),
                in_array($field, self::TIMES, true) => self::time($value),
                in_array($field, self::JSON, true) => self::json($value),
                in_array($field, self::DECIMALS, true) => self::decimal($value),
                default => Value::string($value),
            };
        }

        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * The batch index read back from the stored rows, in position order.
     *
     * @return list<array{0: int, 1: string, 2: string, 3: string}>
     */
    public static function index(string $batchId): array
    {
        // The rows are already a list; this says so to the analyzer.
        // @pest-mutate-ignore: UnwrapArrayValues
        return array_values(DB::table('events')
            ->where('batch_id', $batchId)
            ->orderBy('batch_position')
            ->get(['batch_position', 'event_class', 'occurred_at', 'row_hash'])
            ->map(fn (object $r): array => [Value::int($r->batch_position), Value::string($r->event_class), self::time($r->occurred_at), Value::string($r->row_hash)])
            ->all());
    }

    /**
     * SHA-256 over one line per index entry, "position class occurred_at row_hash\n", in position order.
     * Class and time are in the digest so a later change to them in the index cannot pass for retention.
     *
     * @param  array<int, mixed>  $index
     */
    public static function batchDigest(array $index): string
    {
        $lines = '';
        foreach ($index as $entry) {
            [$position, $class, $occurredAt, $rowHash] = array_values((array) $entry) + [null, null, null, null];
            $lines .= Value::int($position).' '.Value::string($class).' '.Value::string($occurredAt).' '.Value::string($rowHash)."\n";
        }

        return hash('sha256', $lines);
    }

    /**
     * UTC with microseconds, the same text whichever way the value arrives.
     */
    public static function time(mixed $value): string
    {
        $at = $value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse(Value::string($value), 'UTC');

        return $at->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function decimal(mixed $value): string
    {
        $number = Value::float($value);
        // -0.0 prints as "-0.0000" but the column stores 0.0000.
        if ($number === 0.0) {
            $number = 0.0;
        }

        return sprintf('%.4F', $number);
    }

    private static function json(mixed $value): mixed
    {
        $decoded = is_string($value) ? json_decode($value, true, 64, JSON_THROW_ON_ERROR) : $value;

        return self::sortKeys($decoded);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
