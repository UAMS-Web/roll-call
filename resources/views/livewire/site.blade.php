@php use App\Support\Display; use Illuminate\Support\Carbon; use Illuminate\Support\Str; @endphp
<div wire:poll.60s>
    @php $silent = $install->isSilent(); @endphp
    <p class="small"><a href="{{ route('health') }}">Site health</a> / {{ $install->name }}</p>
    <h1>{{ $site->label() }}
        <span class="badge {{ $silent ? 'bad' : 'good' }}">{{ $install->disabled_at ? 'disabled' : ($silent ? 'silent' : 'reporting') }}</span>
        @if (! empty($install->disabled_classes))<span class="badge warn">Event classes off: {{ implode(', ', $install->disabled_classes) }}</span>@endif
    </h1>
    <p class="intro">One site of {{ $install->name }}. Every section below is limited to this site. Sessions and account roles are shared across a WordPress network, so "on this site" means a person holds a role on this site.</p>

    <article @class(['card', 'health', 'red' => $silent, 'green' => ! $silent, 'disabled' => $install->disabled_at])>
        <dl>
            <dt>Site</dt><dd>@if ($site->url)<a href="{{ $site->url }}" rel="noopener noreferrer">{{ $site->url }}</a>@else - @endif <small>blog {{ $site->blog_id }}</small></dd>
            <dt>Install</dt><dd>{{ $install->name }} <small>{{ $install->environment }}{{ $install->is_multisite ? ', multisite' : '' }}</small></dd>
            <dt>Agent</dt><dd>{{ $install->agent_version ?? '-' }} <small>WP {{ $install->wp_version ?? '?' }}, PHP {{ $install->php_version ?? '?' }}</small></dd>
            <dt>Last ping</dt><dd>{{ Display::ago($install->last_ping_at) }}@if ($install->last_ping_at) <small>({{ Display::time($install->last_ping_at) }})</small>@endif <small>red after {{ $silenceMinutes }} minutes of silence</small></dd>
            <dt>Queued events</dt><dd @class(['hot' => $install->queue_depth > 1000])>{{ number_format($install->queue_depth) }}@if ($install->oldest_queued_at) <small>oldest {{ Display::ago($install->oldest_queued_at) }}</small>@endif</dd>
            @if ($install->last_error)<dt>Last error</dt><dd><span class="err">{{ Str::limit($install->last_error, 160) }}</span></dd>@endif
        </dl>
    </article>

    <h2>Currently logged in <small class="muted">({{ number_format($sessions->total()) }})</small></h2>
    @include('partials.sessions-table')

    <div class="cols">
        <div>
            <h2>Logins</h2>
            <div class="toolbar">
                <div class="seg">
                    @foreach (\App\Livewire\SitePage::PERIODS as $d)
                        <button wire:click="setDays({{ $d }})" @class(['on' => $days === $d])>{{ $d }} days</button>
                    @endforeach
                </div>
                <small class="muted">{{ number_format($loginTotals['logins']) }} logins by {{ number_format($loginTotals['people']) }} {{ Str::plural('account', $loginTotals['people']) }}. <a href="{{ route('logins', ['scope' => $scopeParam, 'days' => $days]) }}">Most logins</a></small>
            </div>
            <table class="grid">
                <thead><tr><th>Person</th><th class="num">Logins</th><th class="num">Distinct IPs</th><th class="num">Distinct browsers</th><th>Last login</th></tr></thead>
                <tbody>
                @forelse ($topPeople as $r)
                    <tr>
                        <td>@if ($r->person_key > 0)<a href="{{ route('person', $r->person_key) }}"><strong>{{ $r->person }}</strong></a>@else<strong>{{ $r->person }}</strong>@endif@if ($r->logins && $r->logins !== $r->person)<br><small>{{ $r->logins }}</small>@endif</td>
                        <td class="num">{{ number_format($r->logins_count) }}</td>
                        <td class="num {{ $r->distinct_ips >= 5 ? 'hot' : '' }}">{{ $r->distinct_ips }}</td>
                        <td class="num {{ $r->distinct_uas >= 4 ? 'hot' : '' }}">{{ $r->distinct_uas }}</td>
                        <td class="nowrap">{{ Display::time(Carbon::parse($r->last_login)) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty">No logins on this site in the last {{ $days }} days.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div>
            <h2>People seen from multiple IPs</h2>
            <table class="grid">
                <thead><tr><th>Person</th><th class="num">Score</th><th>What was seen</th></tr></thead>
                <tbody>
                @forelse ($multipleIps as $identityId => $group)
                    @php $score = $scores[$identityId] ?? 0; @endphp
                    <tr wire:key="mi{{ $identityId }}">
                        <td>@include('partials.person-link', ['identity' => $group->first()->identity, 'fallback' => 'person #'.$identityId])</td>
                        <td class="num"><span class="badge {{ $score >= config('rollcall.signals.badge_red') ? 'bad' : ($score >= config('rollcall.signals.badge_amber') ? 'warn' : '') }}">{{ $score }}</span></td>
                        <td>@foreach ($group as $s)<small><strong>{{ $s->label() }}</strong>, {{ Display::time($s->last_seen_at) }}: {{ $s->evidence }}</small>@if (! $loop->last)<br>@endif @endforeach</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="empty">Nobody with a role here has sessions open from more than one address or browser.</td></tr>
                @endforelse
                </tbody>
            </table>
            <p class="muted small">Acknowledge or snooze these on <a href="{{ route('multiple-ips') }}">Multiple IPs</a> or the person page.</p>
        </div>
    </div>

    <div class="cols">
        <div>
            <h2>Failed logins, last 24 hours <small class="muted">({{ number_format($failedTotal) }})</small></h2>
            <table class="grid">
                <thead><tr><th>Username tried</th><th>Account exists?</th><th class="num">Attempts</th><th class="num">IPs</th></tr></thead>
                <tbody>
                @forelse ($failedByUsername as $r)
                    <tr>
                        <td><strong>{{ $r->username }}</strong></td>
                        <td>@if ($r->account_exists)<span class="badge warn">yes</span>@else<span class="muted">no</span>@endif</td>
                        <td class="num">{{ number_format($r->attempts) }}</td>
                        <td class="num">{{ $r->distinct_ips }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">No failed logins on this site in the last 24 hours.</td></tr>
                @endforelse
                </tbody>
            </table>
            <table class="grid">
                <thead><tr><th>Source IP</th><th class="num">Attempts</th><th class="num">Usernames</th><th>Last</th></tr></thead>
                <tbody>
                @forelse ($failedByIp as $r)
                    @php $last = Carbon::parse($r->last_attempt); @endphp
                    <tr>
                        <td class="nowrap">{{ Display::ip(auth()->user(), $r->ip, $r->ip_hash, $last) }}<br><span class="ipc ipc-{{ $r->ip_class }}">{{ $r->ip_class }}</span></td>
                        <td class="num {{ $r->attempts >= 50 ? 'hot' : '' }}">{{ number_format($r->attempts) }}</td>
                        <td class="num">{{ $r->usernames }}</td>
                        <td class="nowrap">{{ Display::time($last) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">No failed logins on this site in the last 24 hours.</td></tr>
                @endforelse
                </tbody>
            </table>
            <p class="muted small"><a href="{{ route('failed', ['scope' => $scopeParam]) }}">Failed logins</a> for this site, with longer periods and the block list.</p>
        </div>
        <div>
            <h2>Accounts</h2>
            <table class="grid">
                <thead><tr><th>List</th><th class="num">Accounts</th></tr></thead>
                <tbody>
                @foreach ($accountCounts as $list => $n)
                    <tr>
                        <td><a href="{{ route('accounts', ['scope' => $scopeParam, 'list' => $list]) }}">{{ $accountLabels[$list] }}</a></td>
                        <td class="num">{{ number_format($n) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="muted small">Counts people with a role on this site. The links open Accounts with the site picker set to this site.</p>
        </div>
    </div>

    <h2>Recent activity</h2>
    <table class="grid">
        <thead><tr><th>When</th><th>Person</th><th>Event</th><th>Object</th><th>IP</th><th>Browser</th></tr></thead>
        <tbody>
        @forelse ($recent as $e)
            @include('partials.event-row', ['e' => $e, 'showSite' => false])
        @empty
            <tr><td colspan="6" class="empty">No events from this site yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    <p class="muted small">The last 25 events. <a href="{{ route('activity', ['scope' => $scopeParam]) }}">Activity feed</a> for this site, with filters and search.</p>
</div>
