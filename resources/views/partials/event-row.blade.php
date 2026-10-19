@php use App\Support\Display; @endphp
<tr>
    <td class="nowrap" title="{{ $e->occurred_at->toIso8601ZuluString('microsecond') }}">{{ Display::time($e->occurred_at, 'M j, g:i:s a') }}</td>
    @if ($showSite ?? true)
        @php $subsite = $e->install?->is_multisite && $e->site && $e->site->label() !== $e->install->name; @endphp
        <td>@if ($e->site && ! $subsite)<a href="{{ route('site', $e->site_id) }}">{{ $e->install->name ?? '' }}</a>@else{{ $e->install->name ?? '' }}@endif@if ($subsite)<br><small><a href="{{ route('site', $e->site_id) }}">{{ $e->site->label() }}</a></small>@endif</td>
    @endif
    @if ($showPerson ?? true)
        <td>@include('partials.person-link', ['identity' => $e->account?->identity, 'fallback' => $e->user_login])@if ($e->user_login && $e->account?->identity && $e->account->identity->display_name !== $e->user_login)<br><small>{{ $e->user_login }}</small>@endif</td>
    @endif
    <td><span class="ev ev-{{ $e->event_class }}">{{ $e->event }}</span>
        @if ($e->event === 'login.failed' && isset($e->meta['username']))<br><small>tried {{ $e->meta['username'] }}{{ ($e->meta['username_exists'] ?? false) ? '' : ' (no such account)' }}</small>@endif
        @if ($e->event === 'mcp.call')<br><small>{{ $e->meta['ability'] ?? '' }}: {{ $e->meta['outcome'] ?? '' }}{{ isset($e->meta['duration_ms']) ? ', '.$e->meta['duration_ms'].' ms' : '' }}</small>@endif
        @if ($e->event === 'gf.entries_exported')<br><small>{{ $e->meta['field_count'] ?? 0 }} fields{{ ! empty($e->meta['start_date']) || ! empty($e->meta['end_date']) ? ', '.($e->meta['start_date'] ?? '...').' to '.($e->meta['end_date'] ?? '...') : '' }}</small>@endif
        @if ($e->event === 'gf.notification_changed')<br><small>{{ $e->meta['count'] ?? 0 }} notifications, {{ $e->meta['active'] ?? 0 }} active</small>@endif
        @if (str_starts_with($e->event, 'form_marshal.') && ! empty($e->meta['reason']))<br><small>reason: {{ $e->meta['reason'] }}</small>@endif
        @if ($e->event === 'rollcall.classes_changed')<br><small>event classes off: {{ implode(', ', (array) ($e->meta['to'] ?? [])) ?: 'none' }} (was {{ implode(', ', (array) ($e->meta['from'] ?? [])) ?: 'none' }})</small>@endif
        @if ($e->event === 'user.role_changed')<br><small>{{ implode(', ', (array) ($e->meta['from'] ?? [])) ?: 'none' }} to {{ implode(', ', (array) ($e->meta['to'] ?? [])) ?: 'none' }}</small>@endif
    </td>
    <td>@if ($e->object_type){{ $e->object_type }} {{ $e->object_id ? '#'.$e->object_id : '' }}@if ($e->object_label)<br><small>{{ $e->object_label }}</small>@endif @else - @endif</td>
    <td class="nowrap">{{ Display::ip(auth()->user(), $e->ip, $e->ip_hash, $e->occurred_at) }}<br><span class="ipc ipc-{{ $e->ip_class }}">{{ $e->ip_class }}</span></td>
    <td>{{ $e->ua_family ?? '-' }}@if ($e->ua_os)<br><small>{{ $e->ua_os }}</small>@endif</td>
</tr>
