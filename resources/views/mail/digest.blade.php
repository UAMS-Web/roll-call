@php use App\Support\Display; @endphp
<x-mail::message>
# {{ $d['title'] }}

Covering {{ $d['period'] }}, as of {{ Display::time(now(), 'M j, Y g:i a') }} Central.

@if ($d['type'] === 'daily')
## New signals ({{ $d['signals']->count() }})

@forelse ($d['signals'] as $s)
- **{{ $s->label() }}** (weight {{ $s->weight }}) for {{ $s->identity?->label() ?? $s->install?->name ?? 'the estate' }}: {{ $s->evidence }}
@empty
None.
@endforelse

## Top failed-login sources

@forelse ($d['failedSources'] as $f)
- {{ $f->attempts }} attempts, {{ $f->usernames }} usernames, from a {{ $f->ip_class }} address{{ $f->city ? ' in '.$f->city : '' }} ({{ substr($f->ip_hash, 0, 8) }})
@empty
None.
@endforelse

## Accounts that just went 120 days without a login

@forelse ($d['newlyStale'] as $a)
- {{ $a->user_login }} on {{ $a->install->name }}
@empty
None.
@endforelse

## Installs with problems

@forelse ($d['installProblems'] as $i)
- {{ $i->name }}: {{ $i->isSilent() ? 'no health ping since '.Display::time($i->last_ping_at) : 'reporting' }}{{ $i->last_error ? '; last error: '.\Illuminate\Support\Str::limit($i->last_error, 140) : '' }}
@empty
None.
@endforelse
@else
## Most logins

@forelse ($d['mostLogins'] as $r)
- {{ $r->person }}: {{ $r->logins }} logins, {{ $r->ips }} addresses, {{ $r->browsers }} browsers
@empty
None.
@endforelse

## Sharing candidates

@forelse ($d['sharing'] as $s)
- {{ $s->identity?->label() }}: {{ $s->evidence }}
@empty
None.
@endforelse

## Role and account changes

@forelse ($d['roleChanges'] as $e)
- {{ Display::time($e->occurred_at) }}: {{ $e->event }} for {{ $e->object_label ?? $e->user_login }} on {{ $e->install->name }}
@empty
None.
@endforelse

## Reports produced

{{ $d['exports'] }} {{ \Illuminate\Support\Str::plural('export', $d['exports']) }} downloaded this week.
@endif

<x-mail::button :url="route('alerts')">
Open Roll Call
</x-mail::button>
</x-mail::message>
