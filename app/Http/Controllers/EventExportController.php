<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\DashboardAudit;
use App\Models\Event;
use App\Models\Identity;
use App\Support\Display;
use App\Support\ExportSigner;
use App\Support\Scope;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * HIPAA Office export: every event in a Central date range, optionally for one person, limited by
 * the site picker. CSV rows carry their batch ID and batch body hash; the PDF summary lists every
 * batch, the SHA-256 of the CSV, and a signature over all of it. Operators and reviewers only.
 */
class EventExportController extends Controller
{
    private const int MAX_ROWS = 200000;

    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'identity' => ['nullable', 'integer'],
            'format' => ['required', 'in:csv,pdf'],
        ]);

        $tz = (string) config('rollcall.display_timezone');
        $from = Carbon::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', $data['to'], $tz)->startOfDay()->addDay();
        $identity = isset($data['identity']) ? Identity::query()->findOrFail((int) $data['identity']) : null;
        $scope = Scope::current();

        $query = Event::query()->with(['install', 'site', 'account.identity'])
            ->whereBetween('occurred_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->orderBy('occurred_at')->orderBy('id');
        $scope->applyToEvents($query->getQuery());
        if ($identity !== null) {
            $query->whereIn('account_id', $identity->accounts()->select('id'));
        }

        $events = $query->limit(self::MAX_ROWS + 1)->get();
        abort_if($events->count() > self::MAX_ROWS, 422, 'More than '.self::MAX_ROWS.' events; narrow the date range.');

        $batches = Batch::query()->with('install')->whereIn('id', $events->pluck('batch_id')->unique())->orderBy('received_at')->get()->keyBy('id');
        $csv = $this->csv($events, $batches, $tz, $request);
        $csvSha = hash('sha256', $csv);

        $manifest = json_encode([
            'hub' => config('app.url'),
            'from' => $data['from'],
            'to' => $data['to'],
            'timezone' => $tz,
            'scope' => $scope->value() ?: 'all',
            'identity' => $identity?->id,
            'rows' => $events->count(),
            'csv_sha256' => $csvSha,
            'batches' => $batches->map(fn (Batch $b): string => $b->id.':'.$b->body_hash)->values()->all(),
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'generated_by' => $request->user()?->email,
        ], JSON_UNESCAPED_SLASHES);
        $signature = ExportSigner::sign((string) $manifest);

        DashboardAudit::record('export', 'events:'.$data['format'], [
            'from' => $data['from'], 'to' => $data['to'], 'identity' => $identity?->id,
            'scope' => $scope->value() ?: 'all', 'rows' => $events->count(), 'csv_sha256' => $csvSha,
        ]);

        $name = 'roll-call-events-'.$data['from'].'-to-'.$data['to'].($identity ? '-person-'.$identity->id : '');

        if ($data['format'] === 'csv') {
            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$name.'.csv"',
                'X-RollCall-CSV-SHA256' => $csvSha,
            ]);
        }

        $pdf = Pdf::loadView('exports.summary', [
            'events' => $events,
            'batches' => $batches,
            'counts' => $events->countBy('event')->sortKeys(),
            'identity' => $identity,
            'from' => $data['from'],
            'to' => $data['to'],
            'scope' => $scope,
            'csvSha' => $csvSha,
            'manifest' => $manifest,
            'signature' => $signature,
        ])->setPaper('letter');

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'-summary.pdf"',
        ]);
    }

    /**
     * @param  Collection<int, Event>  $events
     * @param  \Illuminate\Support\Collection<string, Batch>  $batches
     */
    private function csv(Collection $events, \Illuminate\Support\Collection $batches, string $tz, Request $request): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['occurred_at_utc', 'occurred_central', 'install', 'site', 'person', 'login', 'event', 'class', 'object_type', 'object_id', 'object_label', 'ip', 'ip_class', 'ip_hash', 'city', 'browser', 'batch_id', 'batch_body_sha256'], escape: '');

        foreach ($events as $e) {
            fputcsv($out, [
                $e->occurred_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
                $e->occurred_at->copy()->setTimezone($tz)->format('Y-m-d H:i:s'),
                self::cell($e->install->name),
                self::cell($e->site->label()),
                self::cell($e->account?->identity?->label() ?? ''),
                self::cell((string) $e->user_login),
                $e->event,
                $e->event_class,
                self::cell((string) $e->object_type),
                self::cell((string) $e->object_id),
                self::cell((string) $e->object_label),
                $e->ip === null ? '' : Display::ip($request->user(), $e->ip, $e->ip_hash, $e->occurred_at),
                $e->ip_class,
                (string) $e->ip_hash,
                self::cell(trim(($e->geo_city ?? '').' '.($e->geo_region ?? ''))),
                self::cell(trim(($e->ua_family ?? '').' '.($e->ua_os ?? ''))),
                $e->batch_id,
                $batches[$e->batch_id]->body_hash ?? '',
            ], escape: '');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
