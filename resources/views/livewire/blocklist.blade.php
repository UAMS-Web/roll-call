@php use App\Support\Display; @endphp
<div>
    <h1>Block list</h1>
    <p class="intro">Addresses that cannot log in to WordPress, the one thing Roll Call enforces. It stops login attempts (wp-login.php and XML-RPC) from these addresses; it never ends a session already open. Every entry expires. Agents pick up changes with their next health ping, within 5 minutes. Campus, VA, and ACH known networks, private addresses, and ranges wider than /24 are refused.</p>

    @can('manage-blocklist')
        <form wire:submit="add" class="filters">
            <label>Address or range <input type="text" wire:model="cidr" placeholder="203.0.113.7" required></label>
            <label>For
                <select wire:model="days">@foreach (\App\Services\Blocklist::DURATIONS as $d)<option value="{{ $d }}">{{ $d }} {{ \Illuminate\Support\Str::plural('day', $d) }}</option>@endforeach</select>
            </label>
            <label>Where
                <select wire:model="installId"><option value="">Every install</option>@foreach ($installs as $i)<option value="{{ $i->id }}">{{ $i->name }}</option>@endforeach</select>
            </label>
            <label class="grow">Reason <input type="text" wire:model="reason" placeholder="Password guessing against admin accounts" required></label>
            <button type="submit" class="button">Block</button>
        </form>
        @error('cidr')<p class="err">{{ $message }}</p>@enderror
        @error('reason')<p class="err">{{ $message }}</p>@enderror
    @endcan

    <div class="toolbar">
        <div class="seg">
            @foreach (['active' => 'Active', 'expired' => 'Expired', 'removed' => 'Removed'] as $key => $label)
                <button wire:click="$set('show', '{{ $key }}')" @class(['on' => $show === $key])>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <table class="grid">
        <thead><tr><th>Address</th><th>Where</th><th>Reason</th><th>Added</th><th>{{ $show === 'removed' ? 'Removed' : 'Expires' }}</th>@can('manage-blocklist')<th></th>@endcan</tr></thead>
        <tbody>
        @forelse ($entries as $b)
            <tr wire:key="b{{ $b->id }}">
                <td class="nowrap"><code>{{ auth()->user()->canSeeRawIp($b->created_at) ? $b->cidr : 'hash '.substr(hash_hmac('sha256', $b->cidr, (string) config('rollcall.ip_hash_salt')), 0, 10) }}</code></td>
                <td>{{ $b->install?->name ?? 'Every install' }}</td>
                <td class="small">{{ $b->reason }}</td>
                <td class="nowrap">{{ Display::time($b->created_at) }}<br><small>{{ $b->creator?->name }}</small></td>
                <td class="nowrap">@if ($b->removed_at){{ Display::time($b->removed_at) }}<br><small>{{ $b->remover?->name }}</small>@else{{ Display::time($b->expires_at) }}<br><small>{{ $b->expires_at->isFuture() ? 'in '.$b->expires_at->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) : 'expired' }}</small>@endif</td>
                @can('manage-blocklist')<td>@if ($b->isActive())<button class="link" wire:click="remove({{ $b->id }})" wire:confirm="Unblock this entry?">Unblock</button>@endif</td>@endcan
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No {{ $show }} entries.</td></tr>
        @endforelse
        </tbody>
    </table>

    <h2>Delivery</h2>
    <p class="muted small">Whether each install's agent reported the current list in its last health ping.</p>
    <table class="grid">
        <thead><tr><th>Install</th><th>Last ping</th><th>Block list</th></tr></thead>
        <tbody>
        @foreach ($installs as $i)
            <tr><td>{{ $i->name }}</td><td>{{ Display::ago($i->last_ping_at) }}</td>
                <td>@if ($sync[$i->id])<span class="badge good">current</span>@elseif ($i->blocklist_version === null)<span class="badge">not reported</span>@else<span class="badge warn">waiting for next ping</span>@endif</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
