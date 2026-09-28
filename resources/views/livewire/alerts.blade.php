<div wire:poll.60s>
    <h1>Alerts</h1>
    <p class="intro">Signals with weight {{ config('rollcall.signals.alert_weight') }} or more from the last {{ config('rollcall.signals.score_days') }} days, newest first. Operators can acknowledge or snooze them; every action is logged.</p>
    @if ($blockMessage)<p class="flash">{{ $blockMessage }}</p>@endif
    <div class="toolbar">
        <div class="seg">
            @foreach (['open' => 'Open', 'snoozed' => 'Snoozed', 'acknowledged' => 'Acknowledged'] as $key => $label)
                <button wire:click="$set('show', '{{ $key }}')" @class(['on' => $show === $key])>{{ $label }}</button>
            @endforeach
        </div>
        @can('acknowledge-signals')
            <label class="small">Note to save with the next acknowledgement <input type="text" wire:model="ackNote" maxlength="1000" class="wide"></label>
        @endcan
    </div>
    @forelse ($signals as $s)
        @include('partials.signal-card', ['s' => $s])
    @empty
        <p class="empty">No {{ $show }} alerts.</p>
    @endforelse
    {{ $signals->links('partials.pager') }}
</div>
