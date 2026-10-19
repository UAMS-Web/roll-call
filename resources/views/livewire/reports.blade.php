@php use App\Support\Display; @endphp
<div>
    <h1>Reports</h1>
    <div class="toolbar">
        <div class="seg">
            @foreach (['export' => 'HIPAA Office export', 'offhours' => 'Off-hours activity', 'daily' => 'Daily digest preview', 'weekly' => 'Weekly digest preview'] as $key => $label)
                <button wire:click="$set('tab', '{{ $key }}')" @class(['on' => $tab === $key])>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    @if ($tab === 'export')
        <p class="intro">Every event in a date range (Central), for everyone or one person, limited by the site picker. The CSV has one row per event with its batch and batch hash. The PDF summary lists every batch, the CSV's SHA-256, and a signature. The JSON file has the same rows plus its own signed manifest, so it can be checked on its own. Only operators get IP addresses in an export; reviewers get the IP class and a hash for every row, however recent. Every export is logged.</p>
        @can('export')
            <div class="filters">
                <label>From <input type="date" wire:model.live="from"></label>
                <label>To <input type="date" wire:model.live="to"></label>
                <label class="grow">Person (optional)
                    @if ($identity)
                        <span><strong>{{ $identity->label() }}</strong> <button type="button" class="link" wire:click="pick(null)">change</button></span>
                    @else
                        <input type="search" wire:model.live.debounce.400ms="personSearch" placeholder="everyone; type a name or login to pick one person">
                    @endif
                </label>
            </div>
            @if (! $identity && ! empty($matches))
                <ul class="picklist">@foreach ($matches as $m)<li><button class="link" wire:click="pick({{ $m->id }})">{{ $m->label() }}</button></li>@endforeach</ul>
            @endif
            @php $params = array_filter(['from' => $from, 'to' => $to, 'identity' => $identity?->id]); $scopeNow = \App\Support\Scope::current(); @endphp
            <p class="scope-note"><strong>Covers:</strong> {{ $scopeNow->isAll() ? 'all installs' : ($scopeNow->siteId ? 'one site: '.(\App\Models\Site::find($scopeNow->siteId)?->label() ?? '') : 'one install: '.(\App\Models\Install::find($scopeNow->installId)?->name ?? '')) }}. Change it with the "Showing" picker at the top.</p>
            <p><a class="button" href="{{ route('reports.export', $params + ['format' => 'csv']) }}">Download CSV</a>
               <a class="button" href="{{ route('reports.export', $params + ['format' => 'json']) }}">Download JSON</a>
               <a class="button" href="{{ route('reports.export', $params + ['format' => 'pdf']) }}">Download PDF summary</a></p>
        @else
            <p class="muted">Your role can view reports but not export them.</p>
        @endcan
    @elseif ($tab === 'offhours')
        <p class="intro">Logins outside 6 a.m. to 8 p.m. Central on weekdays, or between midnight and 5 a.m. any day, unless the person's own three-week history shows that hour is normal for them.</p>
        <div class="filters">
            <label>From <input type="date" wire:model.live="from"></label>
            <label>To <input type="date" wire:model.live="to"></label>
        </div>
        <table class="grid">
            <thead><tr><th>When</th><th>Person</th><th>Details</th></tr></thead>
            <tbody>
            @forelse ($offHours as $s)
                <tr><td class="nowrap">{{ Display::time($s->last_seen_at) }}</td><td>@include('partials.person-link', ['identity' => $s->identity, 'fallback' => '-'])</td><td>{{ $s->evidence }}</td></tr>
            @empty
                <tr><td colspan="3" class="empty">No off-hours logins in this range.</td></tr>
            @endforelse
            </tbody>
        </table>
    @else
        <p class="intro">What the {{ $tab }} email would contain if it went out now. It goes to the addresses in ROLLCALL_ALERT_EMAILS {{ $tab === 'daily' ? 'every day at 7 a.m.' : 'every Monday at 7 a.m.' }} Central.</p>
        <iframe class="digest" sandbox="" srcdoc="{{ $digestHtml }}" title="{{ ucfirst($tab) }} digest preview"></iframe>
    @endif
</div>
