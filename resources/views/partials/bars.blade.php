{{-- $points: list of ['label' => string, 'value' => int], $max: int --}}
<div class="bars" role="img" aria-label="{{ $label ?? 'Counts over time' }}">
    @foreach ($points as $p)
        <div class="bar" title="{{ $p['label'] }}: {{ $p['value'] }}">
            <span style="height: {{ max(2, round($p['value'] / $max * 100)) }}%" @class(['zero' => $p['value'] === 0])></span>
        </div>
    @endforeach
</div>
<div class="bars-axis"><span>{{ $points[0]['label'] ?? '' }}</span><span>{{ $points[count($points) - 1]['label'] ?? '' }}</span></div>
