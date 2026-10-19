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

    @include('partials.sessions-table')
</div>
