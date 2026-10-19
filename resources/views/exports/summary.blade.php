@php use App\Support\Display; @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1d2433; }
h1 { font-size: 16px; margin: 0 0 4px; } h2 { font-size: 12px; margin: 14px 0 4px; }
table { width: 100%; border-collapse: collapse; } th, td { border: 1px solid #ccd; padding: 3px 4px; text-align: left; vertical-align: top; }
th { background: #eef1f6; } .mono { font-family: DejaVu Sans Mono, monospace; font-size: 8px; word-break: break-all; }
</style></head><body>
<h1>Roll Call export summary</h1>
<p>Events from {{ $from }} through {{ $to }} (Central){{ $identity ? ', for '.$identity->label() : '' }}{{ $scope->isAll() ? '' : ', limited to '.$scope->value() }}.<br>
Generated {{ Display::time(now(), 'M j, Y g:i a') }} Central by {{ auth()->user()?->name }} ({{ auth()->user()?->role }}).</p>

<h2>Totals</h2>
<table><tr><th>Event</th><th>Rows</th></tr>
@foreach ($counts as $event => $n)<tr><td>{{ $event }}</td><td>{{ number_format($n) }}</td></tr>@endforeach
<tr><th>All events</th><th>{{ number_format($events->count()) }}</th></tr></table>

<h2>How to check this export</h2>
<p>The CSV downloaded with the same settings has SHA-256 <span class="mono">{{ $csvSha }}</span>. Each CSV row names the batch it arrived in and that batch's body hash. The hub stored each batch's hash when the agent sent it and rejects any batch it has seen before, and events cannot be edited in the hub's database. Each CSV row also carries its row hash, and each batch below its events digest: an operator can recompute both from the hub's database at any time with <span class="mono">php artisan rollcall:verify-integrity</span>, and a digest that later differs from the one printed here means the stored events changed after this export. An operator can confirm the manifest below with <span class="mono">php artisan rollcall:verify-export</span>.</p>

<h2>Batches ({{ $batches->count() }})</h2>
<table><tr><th>Batch</th><th>Install</th><th>Stream</th><th>Sequence</th><th>Received (Central)</th><th>Body SHA-256</th><th>Events digest</th></tr>
@foreach ($batches as $b)
<tr><td class="mono">{{ $b->id }}</td><td>{{ $b->install->name ?? '' }}</td><td>{{ $b->stream }}</td><td>{{ $b->sequence }}</td><td>{{ Display::time($b->received_at, 'Y-m-d H:i') }}</td><td class="mono">{{ $b->body_hash }}</td><td class="mono">@if ($b->events_digest){{ $b->events_digest }} ({{ number_format((int) $b->event_count) }} events)@else none (stored before digests)@endif</td></tr>
@endforeach
</table>

<h2>Manifest</h2>
<p class="mono">{{ $manifest }}</p>
<h2>Signature</h2>
<p class="mono">{{ $signature }}</p>
<p>This product includes GeoLite Data created by MaxMind, available from https://www.maxmind.com.</p>
</body></html>
