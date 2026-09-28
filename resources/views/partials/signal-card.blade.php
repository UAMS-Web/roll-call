@php use App\Support\Display; /** @var \App\Models\Signal $s */ @endphp
<div class="signal w{{ min($s->weight, 8) }}" wire:key="sig{{ $s->id }}">
    <div class="signal-head">
        <span class="badge {{ $s->weight >= 6 ? 'bad' : ($s->weight >= 4 ? 'warn' : '') }}">{{ $s->weight }}</span>
        <strong>{{ $s->label() }}</strong>
        @if ($showWho ?? true)
            <span>for @if ($s->identity)<a href="{{ route('person', $s->identity_id) }}">{{ $s->identity->label() }}</a>@elseif ($s->install){{ $s->install->name }}@else the estate @endif</span>
        @endif
        <small class="muted">{{ Display::time($s->last_seen_at) }}@if (! $s->first_seen_at->equalTo($s->last_seen_at)), first {{ Display::time($s->first_seen_at) }}@endif</small>
    </div>
    <p>{{ $s->evidence }}</p>
    @if ($s->acknowledged_at)
        <p class="small muted">Acknowledged by {{ $s->acknowledger?->name ?? 'unknown' }} {{ Display::time($s->acknowledged_at) }}@if ($s->acknowledged_note): "{{ $s->acknowledged_note }}"@endif</p>
    @elseif ($s->snoozed_until && $s->snoozed_until->isFuture())
        <p class="small muted">Snoozed until {{ Display::time($s->snoozed_until) }}</p>
    @endif
    <div class="signal-actions">
        @can('acknowledge-signals')
            @if (! $s->acknowledged_at)
                <button class="link" wire:click="acknowledge({{ $s->id }})">Acknowledge</button>
                <button class="link" wire:click="snooze({{ $s->id }}, 1)">Snooze 1 day</button>
                <button class="link" wire:click="snooze({{ $s->id }}, 7)">Snooze 7 days</button>
            @endif
        @endcan
        <button class="link" wire:click="ticket({{ $s->id }})">{{ ($ticketFor ?? null) === $s->id ? 'Hide ticket text' : 'Open ticket' }}</button>
        @if ($s->identity_id)<a href="{{ route('person', $s->identity_id) }}#notes">Add note</a>@endif
        @if ($s->kind === 'failed_login_burst')@can('manage-blocklist')<button class="link" wire:click="blockSource({{ $s->id }})" wire:confirm="Block this address from logging in to every install for 7 days?">Block this address</button>@endcan @endif
    </div>
    @if (($ticketFor ?? null) === $s->id)
        <textarea class="ticket" rows="11" readonly onclick="this.select()">{{ $s->ticketMarkdown() }}</textarea>
        <p class="small muted">Click the box to select it, then copy it into a ticket.</p>
    @endif
</div>
