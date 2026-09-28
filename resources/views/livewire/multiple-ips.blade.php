<div wire:poll.60s>
    <h1>Sessions from multiple IPs</h1>
    <p class="intro">People with sessions open at the same time from different addresses or in different browsers. That can be one person on a laptop and a phone, or a shared account. The score is the sum of all their open signals from the last {{ config('rollcall.signals.score_days') }} days.</p>
    @if ($blockMessage)<p class="flash">{{ $blockMessage }}</p>@endif
    @forelse ($people as $identityId => $signals)
        @php $identity = $signals->first()->identity; $score = $scores[$identityId] ?? 0; @endphp
        <div class="card" wire:key="p{{ $identityId }}">
            <h2 class="flat"><a href="{{ route('person', $identityId) }}">{{ $identity?->label() }}</a>
                <span class="badge {{ $score >= config('rollcall.signals.badge_red') ? 'bad' : ($score >= config('rollcall.signals.badge_amber') ? 'warn' : '') }}">score {{ $score }}</span></h2>
            @foreach ($signals as $s)
                @include('partials.signal-card', ['s' => $s, 'showWho' => false])
            @endforeach
        </div>
    @empty
        <p class="empty">Nobody has sessions open from more than one address or browser right now.</p>
    @endforelse
</div>
