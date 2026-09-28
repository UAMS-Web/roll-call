{{-- $identity: Identity|null, $fallback: string|null --}}
@if ($identity)
    <a href="{{ route('person', $identity->id) }}"><strong>{{ $identity->label() }}</strong></a>
@else
    <strong>{{ $fallback ?? '-' }}</strong>
@endif
