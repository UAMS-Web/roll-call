@php use App\Support\Display; use Illuminate\Support\Carbon; @endphp
<div wire:poll.60s>
    <h1>Failed logins</h1>
    <p class="intro">{{ number_format($total) }} failed attempts in the period. Usernames that look like email addresses are masked by the agent.</p>

    <div class="toolbar">
        <div class="seg">
            @foreach (array_keys(\App\Livewire\FailedLogins::PERIODS) as $p)
                <button wire:click="setPeriod('{{ $p }}')" @class(['on' => $period === $p])>{{ $p === '24h' ? '24 hours' : ($p === '7d' ? '7 days' : '30 days') }}</button>
            @endforeach
        </div>
    </div>

    <div class="card">
        <strong>Over time</strong> <small class="muted">({{ $period === '24h' ? 'per hour' : 'per day' }}, Central)</small>
        @include('partials.bars', ['points' => $timeline['points'], 'max' => $timeline['max'], 'label' => 'Failed logins over time'])
    </div>

    <div class="cols">
        <div>
            <h2>By username tried</h2>
            <table class="grid">
                <thead><tr><th>Username</th><th>Account exists?</th><th class="num">Attempts</th><th class="num">IPs</th><th class="num">Installs</th><th>Last</th></tr></thead>
                <tbody>
                @forelse ($byUsername as $r)
                    <tr>
                        <td><strong>{{ $r->username }}</strong></td>
                        <td>@if ($r->account_exists)<span class="badge warn">yes</span>@else<span class="muted">no</span>@endif</td>
                        <td class="num">{{ number_format($r->attempts) }}</td>
                        <td class="num">{{ $r->distinct_ips }}</td>
                        <td class="num">{{ $r->installs }}</td>
                        <td class="nowrap">{{ Display::time(Carbon::parse($r->last_attempt)) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">No failed logins in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div>
            <h2>By source IP (brute-force view)</h2>
            <table class="grid">
                <thead><tr><th>IP</th><th class="num">Attempts</th><th class="num">Usernames</th><th class="num">Installs</th><th>First</th><th>Last</th></tr></thead>
                <tbody>
                @forelse ($byIp as $r)
                    @php $last = Carbon::parse($r->last_attempt); @endphp
                    <tr>
                        <td class="nowrap">{{ Display::ip(auth()->user(), $r->ip, $r->ip_hash, $last) }}<br><span class="ipc ipc-{{ $r->ip_class }}">{{ $r->ip_class }}</span></td>
                        <td class="num {{ $r->attempts >= 50 ? 'hot' : '' }}">{{ number_format($r->attempts) }}</td>
                        <td class="num">{{ $r->usernames }}</td>
                        <td class="num">{{ $r->installs }}</td>
                        <td class="nowrap">{{ Display::time(Carbon::parse($r->first_attempt)) }}</td>
                        <td class="nowrap">{{ Display::time($last) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">No failed logins in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
            <p class="muted small">Adding a source to the agent's block list arrives with the block list sync in a later step.</p>
        </div>
    </div>
</div>
