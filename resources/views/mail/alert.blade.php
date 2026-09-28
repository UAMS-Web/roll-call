<x-mail::message>
# {{ $subjectLine }}

{{ $body }}

<x-mail::button :url="$url">
Open in Roll Call
</x-mail::button>

Times are Central. Sign in to acknowledge or snooze this alert.
</x-mail::message>
