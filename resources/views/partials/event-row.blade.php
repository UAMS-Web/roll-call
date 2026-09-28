@php use App\Support\Display; @endphp
<tr>
    <td class="nowrap" title="{{ $e->occurred_at->toIso8601ZuluString('microsecond') }}">{{ Display::time($e->occurred_at, 'M j, g:i:s a') }}</td>
    @if ($showSite ?? true)
        <td>{{ $e->install->name ?? '' }}@if ($e->install?->is_multisite && $e->site)<br><small>{{ $e->site->label() }}</small>@endif</td>
    @endif
    @if ($showPerson ?? true)
        <td>@include('partials.person-link', ['identity' => $e->account?->identity, 'fallback' => $e->user_login])@if ($e->user_login && $e->account?->identity?->display_name !== $e->user_login)<br><small>{{ $e->user_login }}</small>@endif</td>
    @endif
    <td><span class="ev ev-{{ $e->event_class }}">{{ $e->event }}</span>
        @if ($e->event === 'login.failed' && isset($e->meta['username']))<br><small>tried {{ $e->meta['username'] }}{{ ($e->meta['username_exists'] ?? false) ? '' : ' (no such account)' }}</small>@endif
        @if ($e->event === 'user.role_changed')<br><small>{{ implode(', ', (array) ($e->meta['from'] ?? [])) ?: 'none' }} to {{ implode(', ', (array) ($e->meta['to'] ?? [])) ?: 'none' }}</small>@endif
    </td>
    <td>@if ($e->object_type){{ $e->object_type }} {{ $e->object_id ? '#'.$e->object_id : '' }}@if ($e->object_label)<br><small>{{ $e->object_label }}</small>@endif @else - @endif</td>
    <td class="nowrap">{{ Display::ip(auth()->user(), $e->ip, $e->ip_hash, $e->occurred_at) }}<br><span class="ipc ipc-{{ $e->ip_class }}">{{ $e->ip_class }}</span></td>
    <td>{{ $e->ua_family ?? '-' }}@if ($e->ua_os)<br><small>{{ $e->ua_os }}</small>@endif</td>
</tr>
