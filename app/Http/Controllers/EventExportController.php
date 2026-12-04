<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Identity;
use App\Support\ExportSigner;
use App\Support\Scope;
use App\Support\Value;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * HIPAA Office export: every event in a Central date range, optionally for one person, limited by
 * the site picker. CSV rows carry their batch ID and batch body hash; the PDF summary lists every
 * batch, the SHA-256 of the CSV, and a signature over all of it. The JSON export carries the same
 * rows plus its own signed manifest, so it verifies on its own with rollcall:verify-export --json.
 * Every row also carries its row hash and its batch's events digest (DECISIONS.md 152), so an export
 * pins both against later changes in the database.
 * Operators and reviewers only, and only operators get raw IPs.
 */
class EventExportController extends Controller
{
    private const int MAX_ROWS = 200000;

    private const array COLUMNS = ['occurred_at_utc', 'occurred_central', 'install', 'site', 'person', 'login', 'event', 'class', 'object_type', 'object_id', 'object_label', 'ip', 'ip_class', 'ip_hash', 'city', 'browser', 'batch_id', 'batch_body_sha256', 'batch_events_digest', 'row_hash'];

    // Columns that come from WordPress or people, so a spreadsheet must not run them as formulas.
    private const array TEXT_COLUMNS = ['install', 'site', 'person', 'login', 'object_type', 'object_id', 'object_label', 'city', 'browser'];

    public function __invoke(Request $request): Response
    {
        $data = Value::array($request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'identity' => ['nullable', 'integer'],
            'format' => ['required', 'in:csv,pdf,json'],
        ]));
        $fromDate = Value::string($data['from']);
        $toDate = Value::string($data['to']);
        // Validation allows exactly these three; naming them lets each branch below be told apart.
        $format = match (Value::string($data['format'])) {
            'json' => 'json',
            'pdf' => 'pdf',
            default => 'csv',
        };

        $tz = Value::string(config('rollcall.display_timezone'));
        $from = Carbon::parse($fromDate, $tz)->startOfDay();
        $to = Carbon::parse($toDate, $tz)->startOfDay()->addDay();
        $identity = isset($data['identity']) ? Identity::query()->findOrFail(Value::int($data['identity'])) : null;
        $scope = Scope::current();

        $query = Event::query()->with(['install', 'site', 'account.identity'])
            // The midnight that ends the range belongs to the next day's export.
            ->where('occurred_at', '>=', $from->copy()->utc())
            ->where('occurred_at', '<', $to->copy()->utc())
            ->orderBy('occurred_at')->orderBy('id');
        $scope->applyToEvents($query->getQuery());
        if ($identity !== null) {
            $query->whereIn('account_id', $identity->accounts()->select('id'));
        }

        $events = $query->limit(self::MAX_ROWS + 1)->get();
        // Only more than 200,000 stored events show that this call is here; the check itself is tested.
        // @pest-mutate-ignore: RemoveMethodCall
        self::refuseTooMany($events->count());

        $batches = Batch::query()->with('install')->whereIn('id', $events->pluck('batch_id')->unique())->orderBy('received_at')->get()->keyBy('id');
        $rows = $this->rows($events, $batches, $tz, $request);

        $manifestFields = [
            'hub' => config('app.url'),
            'from' => $fromDate,
            'to' => $toDate,
            'timezone' => $tz,
            'scope' => $scope->value() ?: 'all',
            'identity' => $identity?->id,
            'rows' => $events->count(),
        ];
        $manifestTail = [
            'batches' => $batches->map(fn (Batch $b): string => $b->id.':'.$b->body_hash)->values()->all(),
            // Pins each batch's events digest at export time; batches stored before digests are left out.
            'events_digests' => $batches->filter(fn (Batch $b): bool => $b->events_digest !== null)->map(fn (Batch $b): string => $b->id.':'.$b->events_digest)->values()->all(),
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            // The route requires a signed-in user.
            // @pest-mutate-ignore: RemoveNullSafeOperator
            'generated_by' => $request->user()?->email,
        ];

        if ($format === 'json') {
            // The manifest names the format and hashes the rows (not the file), so it is checked by re-encoding them.
            $contentHash = ['events_sha256' => ExportSigner::rowsHash($rows)];
            $manifest = (string) json_encode(['format' => 'json'] + $manifestFields + $contentHash + $manifestTail, JSON_UNESCAPED_SLASHES);
        } else {
            $csv = $this->csv($rows);
            $contentHash = ['csv_sha256' => hash('sha256', $csv)];
            // Encoding fails for a hub URL that is not UTF-8, and here false and an empty string are signed and sent alike.
            // @pest-mutate-ignore: RemoveStringCast
            $manifest = (string) json_encode($manifestFields + $contentHash + $manifestTail, JSON_UNESCAPED_SLASHES);
        }

        $signature = ExportSigner::sign($manifest);

        DashboardAudit::record('export', 'events:'.$format, [
            'from' => $fromDate, 'to' => $toDate, 'identity' => $identity?->id,
            'scope' => $scope->value() ?: 'all', 'rows' => $events->count(),
        ] + $contentHash);

        $name = 'roll-call-events-'.$fromDate.'-to-'.$toDate.($identity ? '-person-'.$identity->id : '');

        if ($format === 'json') {
            $body = json_encode([
                'manifest' => $manifest,
                'signature' => $signature,
                'batches' => $batches->map(fn (Batch $b): array => ['id' => $b->id, 'body_sha256' => $b->body_hash, 'events_digest' => $b->events_digest, 'event_count' => $b->event_count])->values()->all(),
                'events' => $rows,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

            return response($body, 200, [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$name.'.json"',
            ]);
        }

        if ($format === 'csv') {
            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$name.'.csv"',
                'X-RollCall-CSV-SHA256' => $contentHash['csv_sha256'],
            ]);
        }

        $pdf = Pdf::loadView('exports.summary', [
            'events' => $events,
            'batches' => $batches,
            'counts' => $events->countBy('event')->sortKeys(),
            'identity' => $identity,
            'from' => $fromDate,
            'to' => $toDate,
            'scope' => $scope,
            'csvSha' => $contentHash['csv_sha256'],
            'manifest' => $manifest,
            'signature' => $signature,
        ])->setPaper('letter');

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'-summary.pdf"',
        ]);
    }

    private static function refuseTooMany(int $count): void
    {
        abort_if($count > self::MAX_ROWS, 422, 'More than '.self::MAX_ROWS.' events; narrow the date range.');
    }

    /**
     * One row per event with the columns of the CSV. Values are strings or null (never numbers), so the
     * JSON export re-encodes byte for byte when rollcall:verify-export hashes it again.
     *
     * @param  Collection<int, Event>  $events
     * @param  \Illuminate\Support\Collection<string, Batch>  $batches
     * @return list<array<string, string|null>>
     */
    private function rows(Collection $events, \Illuminate\Support\Collection $batches, string $tz, Request $request): array
    {
        // Only operators export raw IPs, whatever the row's age; the screen keeps its own 30-day rule.
        // The route requires a signed-in user, so neither the guard nor the default is used.
        // @pest-mutate-ignore: FalseToTrue, RemoveNullSafeOperator
        $rawIps = $request->user()?->canExportRawIp() ?? false;
        $rows = [];
        foreach ($events as $e) {
            $rows[] = [
                'occurred_at_utc' => $e->occurred_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'occurred_central' => $e->occurred_at->copy()->setTimezone($tz)->format('Y-m-d H:i:s'),
                'install' => $e->install->name,
                'site' => $e->site->label(),
                'person' => $e->account?->identity?->label(),
                'login' => $e->user_login,
                'event' => $e->event,
                'class' => $e->event_class,
                'object_type' => $e->object_type,
                'object_id' => $e->object_id,
                'object_label' => $e->object_label,
                // substr reads a missing hash as an empty string; the cast is for the type.
                // @pest-mutate-ignore: RemoveStringCast
                'ip' => $e->ip === null ? null : ($rawIps ? $e->ip : 'hash '.substr((string) $e->ip_hash, 0, 10)),
                'ip_class' => $e->ip_class,
                'ip_hash' => $e->ip_hash,
                'city' => trim(($e->geo_city ?? '').' '.($e->geo_region ?? '')) ?: null,
                'browser' => trim(($e->ua_family ?? '').' '.($e->ua_os ?? '')) ?: null,
                'batch_id' => $e->batch_id,
                'batch_body_sha256' => $batches[$e->batch_id]->body_hash ?? null,
                'batch_events_digest' => $batches[$e->batch_id]->events_digest ?? null,
                'row_hash' => $e->row_hash,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     */
    private function csv(array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        // fopen returns a stream here, which is neither false nor true.
        // @pest-mutate-ignore: FalseToTrue
        if ($out === false) {
            throw new \RuntimeException('Unable to open temporary stream for CSV export.');
        }

        fputcsv($out, self::COLUMNS, escape: '');

        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $column => $value) {
                // fputcsv writes null as an empty field, as it does an empty string.
                // @pest-mutate-ignore: RemoveStringCast
                $plain = (string) $value;
                $cells[] = in_array($column, self::TEXT_COLUMNS, true) ? self::cell((string) $value) : $plain;
            }

            fputcsv($out, $cells, escape: '');
        }

        rewind($out);
        // Reading the temporary stream returns false only when the read itself fails.
        // @pest-mutate-ignore: RemoveStringCast
        $csv = (string) stream_get_contents($out);
        // The temporary stream is freed when the method returns.
        // @pest-mutate-ignore: RemoveFunctionCall
        fclose($out);

        return $csv;
    }

    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
