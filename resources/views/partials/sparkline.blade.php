{{-- $points: list of ['value' => int, ...], $max: int --}}
@php
    $w = 600; $h = 60; $n = max(1, count($points) - 1);
    $coords = collect($points)->values()->map(fn ($p, $i) => round($i / $n * $w, 1).','.round($h - ($p['value'] / $max) * ($h - 4) - 2, 1))->implode(' ');
@endphp
<svg class="sparkline" viewBox="0 0 {{ $w }} {{ $h }}" preserveAspectRatio="none" role="img" aria-label="{{ $label ?? 'Trend' }}">
    <polyline points="{{ $coords }}" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke"/>
</svg>
