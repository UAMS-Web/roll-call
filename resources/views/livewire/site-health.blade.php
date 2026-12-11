@php use App\Support\Display; @endphp
<div wire:poll.60s>
    <h1>Site health</h1>
    <p class="intro">One card per install. A card turns red when no health ping has arrived for {{ $silenceMinutes }} minutes.</p>

    <div class="cards">
        @forelse ($installs as $i)
            @php $silent = $i->isSilent(); @endphp
            <article @class(['card', 'health', 'red' => $silent, 'green' => ! $silent, 'disabled' => $i->disabled_at])>
                <header>
                    @if ($i->sites->count() === 1)<a href="{{ route('site', $i->sites->first()->id) }}"><strong>{{ $i->name }}</strong></a>@else<strong>{{ $i->name }}</strong>@endif
                    <span class="badge {{ $silent ? 'bad' : 'good' }}">{{ $i->disabled_at ? 'disabled' : ($silent ? 'silent' : 'reporting') }}</span>
                </header>
                <div class="small muted">{{ $i->url }} · {{ $i->environment }}{{ $i->is_multisite ? ' · multisite, '.$i->sites_count.' sites' : '' }}</div>
                <dl>
                    <dt>Last ping</dt><dd>{{ Display::ago($i->last_ping_at) }}@if ($i->last_ping_at) <small>({{ Display::time($i->last_ping_at) }})</small>@endif</dd>
                    <dt>Agent</dt><dd>{{ $i->agent_version ?? '-' }} <small>WP {{ $i->wp_version ?? '?' }}, PHP {{ $i->php_version ?? '?' }}</small></dd>
                    @if (! empty($i->disabled_classes))
                        <dt>Collection</dt><dd><span class="badge warn">Event classes off: {{ implode(', ', $i->disabled_classes) }}</span></dd>
                    @endif
                    <dt>Queued events</dt><dd @class(['hot' => $i->queue_depth > 1000])>{{ number_format($i->queue_depth) }}@if ($i->oldest_queued_at) <small>oldest {{ Display::ago($i->oldest_queued_at) }}</small>@endif</dd>
                    @if ($waiting = $stuck->get($i->id))
                        <dt>Not processed</dt><dd class="hot">{{ number_format($waiting->n) }} {{ \Illuminate\Support\Str::plural('batch', $waiting->n) }} <small>oldest {{ Display::ago(\Illuminate\Support\Carbon::parse($waiting->oldest)) }}</small></dd>
                    @endif
                    <dt>Clock skew</dt><dd @class(['hot' => abs((float) $i->clock_skew_seconds) > 30])>{{ $i->clock_skew_seconds === null ? '-' : number_format((float) $i->clock_skew_seconds, 1).' s' }}</dd>
                    <dt>Events per hour</dt><dd>{{ number_format(($perHour[$i->id] ?? 0) / 24, 1) }} <small>avg 24 h; {{ number_format($lastHour[$i->id] ?? 0) }} in the last hour</small></dd>
                    <dt>Last ship</dt><dd>{{ Display::ago($i->last_ship_at) }}</dd>
                    @if ($i->sites->count() > 1)
                        <dt>Sites</dt><dd>@foreach ($i->sites as $site)<a href="{{ route('site', $site->id) }}">{{ $site->label() }}</a>@if (! $loop->last), @endif @endforeach</dd>
                    @endif
                    <dt>Last error</dt><dd>@if ($i->last_error)<span class="err">{{ \Illuminate\Support\Str::limit($i->last_error, 160) }}</span>@else<span class="muted">none</span>@endif</dd>
                </dl>
            </article>
        @empty
            <p class="empty">No installs registered. Run <code>php artisan rollcall:install-create</code>.</p>
        @endforelse
    </div>
</div>
