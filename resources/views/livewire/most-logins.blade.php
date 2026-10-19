@php use App\Support\Display; @endphp
<div>
    <h1>Most logins</h1>
    <p class="intro">Successful logins in the last {{ $days }} days. Many distinct IPs or browsers beside a high count is the pattern that suggests a shared account.</p>

    <div class="toolbar">
        <div class="seg">
            @foreach ([7, 30, 90] as $d)
                <button wire:click="setDays({{ $d }})" @class(['on' => $days === $d])>{{ $d }} days</button>
            @endforeach
        </div>
        <div class="seg">
            <button wire:click="setBy('person')" @class(['on' => $by === 'person'])>By person</button>
            <button wire:click="setBy('site')" @class(['on' => $by === 'site'])>By site</button>
        </div>
    </div>

    <table class="grid">
        <thead>
        @if ($by === 'person')
            <tr><th>#</th><th>Person</th><th class="num">Logins</th><th class="num">Distinct IPs</th><th class="num">Distinct browsers</th><th class="num">Sites</th><th>Last login</th></tr>
        @else
            <tr><th>#</th><th>Site</th><th class="num">Logins</th><th class="num">People</th><th class="num">Distinct IPs</th><th class="num">Distinct browsers</th><th>Last login</th></tr>
        @endif
        </thead>
        <tbody>
        @forelse ($rows as $i => $r)
            @if ($by === 'person')
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>@if ($r->person_key > 0)<a href="{{ route('person', $r->person_key) }}"><strong>{{ $r->person }}</strong></a>@else<strong>{{ $r->person }}</strong>@endif@if ($r->logins && $r->logins !== $r->person)<br><small>{{ $r->logins }}</small>@endif</td>
                    <td class="num">{{ number_format($r->logins_count) }}</td>
                    <td class="num {{ $r->distinct_ips >= 5 ? 'hot' : '' }}">{{ $r->distinct_ips }}</td>
                    <td class="num {{ $r->distinct_uas >= 4 ? 'hot' : '' }}">{{ $r->distinct_uas }}</td>
                    <td class="num">{{ $r->sites }}</td>
                    <td class="nowrap">{{ Display::time(\Illuminate\Support\Carbon::parse($r->last_login)) }}</td>
                </tr>
            @else
                <tr>
                    <td>{{ $i + 1 }}</td>
                    @if ($r->site && $r->site !== $r->install)
                        <td><strong>{{ $r->install }}</strong><br><small><a href="{{ route('site', $r->site_id) }}">{{ $r->site }}</a></small></td>
                    @else
                        <td><a href="{{ route('site', $r->site_id) }}"><strong>{{ $r->install }}</strong></a></td>
                    @endif
                    <td class="num">{{ number_format($r->logins_count) }}</td>
                    <td class="num">{{ $r->people }}</td>
                    <td class="num">{{ $r->distinct_ips }}</td>
                    <td class="num">{{ $r->distinct_uas }}</td>
                    <td class="nowrap">{{ Display::time(\Illuminate\Support\Carbon::parse($r->last_login)) }}</td>
                </tr>
            @endif
        @empty
            <tr><td colspan="7" class="empty">No logins in this period.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
