@php use App\Support\Display; @endphp
<div>
    <p class="small"><a href="{{ route('accounts') }}">Accounts</a> / person #{{ $identity->id }}</p>
    <h1>{{ $identity->label() }}
        <span class="badge {{ $score >= config('rollcall.signals.badge_red') ? 'bad' : ($score >= config('rollcall.signals.badge_amber') ? 'warn' : '') }}">score {{ $score }}</span>
        @if ($identity->is_web_services)<span class="badge good">Web Services</span>@endif
    </h1>
    <p class="intro">{{ $accounts->count() }} {{ \Illuminate\Support\Str::plural('account', $accounts->count()) }} on {{ $accounts->pluck('install_id')->unique()->count() }} {{ \Illuminate\Support\Str::plural('install', $accounts->pluck('install_id')->unique()->count()) }}, linked by {{ $hashCount }} email {{ \Illuminate\Support\Str::plural('hash', $hashCount) }}.</p>

    @if ($message)<p class="flash" wire:key="flash">{{ $message }}</p>@endif
    @if ($blockMessage)<p class="flash">{{ $blockMessage }}</p>@endif

    <h2>Accounts and roles</h2>
    <table class="grid">
        <thead><tr><th>Install</th><th>Login</th><th>Roles by site</th><th>Registered</th><th>Last login</th><th>Last active</th><th class="num">App passwords</th>@can('manage-identities')<th></th>@endcan</tr></thead>
        <tbody>
        @foreach ($accounts as $a)
            @php $sites = $a->install->sites->keyBy('blog_id'); @endphp
            <tr wire:key="acc{{ $a->id }}" @class(['muted' => $a->deleted_in_wp_at])>
                <td>{{ $a->install->name }}@if ($a->deleted_in_wp_at)<br><span class="badge bad">deleted in WordPress {{ Display::time($a->deleted_in_wp_at, 'M j, Y') }}</span>@endif</td>
                <td>{{ $a->user_login }}<br><small>WordPress user {{ $a->wp_user_id }}</small></td>
                <td>
                    @if ($a->is_super_admin)<span class="badge warn">super admin</span><br>@endif
                    @forelse (collect($a->roles_by_blog ?? [])->filter() as $blog => $roles)
                        <small>@if ($a->install->is_multisite){{ $sites[$blog]?->label() ?? 'blog '.$blog }}: @endif{{ implode(', ', $roles) }}@if (in_array($blog, $a->unfiltered_html_blogs ?? [], true)) <span class="badge">unfiltered HTML</span>@endif</small><br>
                    @empty
                        <small class="muted">no roles</small>
                    @endforelse
                </td>
                <td class="nowrap">{{ Display::time($a->registered_at, 'M j, Y') }}</td>
                <td class="nowrap">{{ $a->last_login_at ? Display::time($a->last_login_at) : 'never' }}</td>
                <td class="nowrap">{{ Display::ago($a->last_seen_at) }}</td>
                <td class="num">{{ $a->app_password_count ?: '-' }}</td>
                @can('manage-identities')
                    <td>@if ($accounts->count() > 1)<button class="link" wire:click="split({{ $a->id }})" wire:confirm="Move {{ $a->user_login }} on {{ $a->install->name }} to a new, separate person?">Split off</button>@endif</td>
                @endcan
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="cols">
        <div>
            <h2>Sessions</h2>
            <table class="grid">
                <thead><tr><th>Install</th><th>Since</th><th>Ended</th><th>IP</th><th>Browser</th></tr></thead>
                <tbody>
                @forelse ($openSessions->concat($recentSessions) as $s)
                    <tr>
                        <td>{{ $s->install->name }}</td>
                        <td class="nowrap">{{ Display::time($s->login_at ?? $s->first_seen_at) }}</td>
                        <td class="nowrap">@if ($s->ended_at){{ Display::time($s->ended_at) }}<br><small>{{ $s->end_reason }}</small>@else<span class="badge good">open</span><br><small>active {{ Display::ago($s->last_seen_at) }}</small>@endif</td>
                        <td class="nowrap">{{ Display::ip(auth()->user(), $s->ip, $s->ip_hash, $s->login_at ?? $s->first_seen_at) }}<br><span class="ipc ipc-{{ $s->ip_class }}">{{ $s->ip_class }}</span></td>
                        <td>{{ $s->ua_family ?? '-' }}@if ($s->ua_os)<br><small>{{ $s->ua_os }}</small>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty">No sessions recorded.</td></tr>
                @endforelse
                </tbody>
            </table>
            <p class="muted small">Open sessions, then the 20 most recent that ended.</p>
        </div>
        <div>
            <h2>Signals: the last {{ config('rollcall.signals.score_days') }} days, and open alerts of any age</h2>
            @forelse ($signals as $s)
                @include('partials.signal-card', ['s' => $s, 'showWho' => false])
            @empty
                <p class="muted">No signals.</p>
            @endforelse
            @can('manage-identities')
                <p class="small"><button class="link" wire:click="toggleWebServices">{{ $identity->is_web_services ? 'Unmark as Web Services' : 'Mark as Web Services' }}</button>
                <span class="muted">Web Services people can install plugins and edit files without a platform_change signal.</span></p>
            @endcan
            <h2>HR directory</h2>
            <p class="muted">A comparison with the HR directory (job title, department, active employment) is planned for a later feed.</p>
            <h2 id="notes">Notes</h2>
            @can('add-note')
                <form wire:submit="addNote" class="note-form">
                    <textarea wire:model="note" rows="3" maxlength="2000" placeholder="Add a note. Notes cannot be edited or removed."></textarea>
                    @error('note')<p class="err">{{ $message }}</p>@enderror
                    <button type="submit" class="button">Add note</button>
                </form>
            @endcan
            @forelse ($notes as $n)
                <div class="note"><p>{{ $n->body }}</p><small class="muted">{{ $n->user?->name ?? 'unknown' }}, {{ Display::time($n->created_at) }}</small></div>
            @empty
                <p class="muted">No notes.</p>
            @endforelse
        </div>
    </div>

    @can('manage-identities')
        <h2>Merge another person into this one</h2>
        <p class="muted small">Use this when one human shows up as two people (for example, different email addresses on different installs). Their accounts, email hashes, and notes move here. Events are not changed.</p>
        <input type="search" wire:model.live.debounce.400ms="mergeSearch" placeholder="Search by name or login" class="wide">
        @if ($candidates->isNotEmpty())
            <table class="grid">
                <tbody>
                @foreach ($candidates as $c)
                    <tr wire:key="cand{{ $c->id }}">
                        <td><a href="{{ route('person', $c->id) }}">{{ $c->label() }}</a><br><small>{{ $c->accounts->map(fn ($a) => $a->user_login.' on '.$a->install->name)->implode('; ') }}</small></td>
                        <td><button class="link" wire:click="merge({{ $c->id }})" wire:confirm="Merge {{ $c->label() }} into {{ $identity->label() }}? This can be undone only by splitting accounts off one at a time.">Merge into this person</button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @elseif (mb_strlen(trim($mergeSearch)) >= 2)
            <p class="muted">No other person matches.</p>
        @endif
    @endcan

    <h2>Timeline</h2>
    <div class="toolbar">
        <label>Class
            <select wire:model.live="class">
                <option value="">All</option>
                @foreach (config('rollcall.event_classes') as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
            </select>
        </label>
    </div>
    <table class="grid">
        <thead><tr><th>When</th><th>Site</th><th>Event</th><th>Object</th><th>IP</th><th>Browser</th></tr></thead>
        <tbody>
        @forelse ($timeline as $e)
            @include('partials.event-row', ['e' => $e, 'showPerson' => false])
        @empty
            <tr><td colspan="6" class="empty">No events.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $timeline->links('partials.pager') }}
</div>
