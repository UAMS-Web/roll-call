@php use App\Support\Display; @endphp
<div wire:poll.30s>
    <h1>{{ $heading }}</h1>
    <p class="intro">{{ $intro }}</p>

    @if ($sparkline)
        <div class="card spark">
            <div class="spark-head"><strong>Active users, last 24 hours</strong><span>15-minute buckets, peak {{ $sparkline['max'] }}</span></div>
            @include('partials.sparkline', ['points' => $sparkline['points'], 'max' => $sparkline['max'], 'label' => 'Active users over the last 24 hours'])
            <div class="bars-axis"><span>{{ Display::time($sparkline['points'][0]['at'], 'g a') }}</span><span>now</span></div>
        </div>
    @endif

    <table class="grid">
        <thead>
        <tr>
            <th><button class="link" wire:click="sortBy('user_login')">Person</button></th>
            <th>Site and role</th>
            <th><button class="link" wire:click="sortBy('login_at')">Since</button></th>
            <th><button class="link" wire:click="sortBy('last_seen_at')">Last active</button></th>
            <th><button class="link" wire:click="sortBy('ip_class')">IP</button></th>
            <th>Browser</th>
            <th>Signals</th>
        </tr>
        </thead>
        <tbody>
        @forelse ($sessions as $s)
            @php
                $account = $s->account;
                $roles = collect($account?->roles_by_blog ?? [])->filter()->map(fn ($r, $blog) => implode(', ', $r));
                $install = $s->install;
                $siteNames = $install->sites->keyBy('blog_id');
            @endphp
            <tr wire:key="s{{ $s->id }}" class="clickable {{ $expanded === $s->id ? 'open' : '' }}" wire:click="toggle({{ $s->id }})">
                <td>@include('partials.person-link', ['identity' => $account?->identity, 'fallback' => $s->user_login])@if ($s->user_login && $account?->identity?->display_name !== $s->user_login)<br><small>{{ $s->user_login }}</small>@endif</td>
                <td>{{ $install->name }}
                    @if ($account?->is_super_admin)<br><span class="badge warn">super admin</span>@endif
                    @foreach ($roles->take(3) as $blog => $r)
                        <br><small>@if ($install->is_multisite){{ $siteNames[$blog]?->label() ?? 'blog '.$blog }}: @endif{{ $r }}</small>
                    @endforeach
                    @if ($roles->count() > 3)<br><small>and {{ $roles->count() - 3 }} more sites</small>@endif
                </td>
                <td class="nowrap">{{ Display::time($s->login_at ?? $s->first_seen_at) }}</td>
                <td class="nowrap">{{ Display::ago($s->last_seen_at) }}@if ($s->last_seen_at)<br><small>{{ Display::time($s->last_seen_at, 'g:i a') }}</small>@endif</td>
                <td class="nowrap">{{ Display::ip(auth()->user(), $s->ip, $s->ip_hash, $s->login_at ?? $s->first_seen_at) }}<br><span class="ipc ipc-{{ $s->ip_class }}">{{ $s->ip_class }}</span></td>
                <td>{{ $s->ua_family ?? '-' }}@if ($s->ua_os)<br><small>{{ $s->ua_os }}</small>@endif</td>
                @php $sig = $signals[$account?->identity_id ?? 0] ?? null; @endphp
                <td>@if ($sig)<span class="badge {{ $sig['score'] >= config('rollcall.signals.badge_red') ? 'bad' : ($sig['score'] >= config('rollcall.signals.badge_amber') ? 'warn' : '') }}">{{ $sig['score'] }}</span>@foreach (array_slice($sig['labels'], 0, 2) as $l)<br><small>{{ $l }}</small>@endforeach @else<span class="muted">-</span>@endif</td>
            </tr>
            @if ($expanded === $s->id)
                <tr class="expand" wire:key="x{{ $s->id }}">
                    <td colspan="7">
                        <strong>Events in this session</strong> <small>(same install and user, from login to now, newest first, up to 50)</small>
                        @if ($events->isEmpty())
                            <p class="muted">No events recorded for this session yet.</p>
                        @else
                            <table class="grid inner">
                                <thead><tr><th>When</th><th>Site</th><th>Event</th><th>Object</th><th>IP</th><th>Browser</th></tr></thead>
                                <tbody>
                                @foreach ($events as $e)
                                    @include('partials.event-row', ['e' => $e, 'showPerson' => false])
                                @endforeach
                                </tbody>
                            </table>
                        @endif
                    </td>
                </tr>
            @endif
        @empty
            <tr><td colspan="7" class="empty">No sessions match.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $sessions->links('partials.pager') }}
</div>
