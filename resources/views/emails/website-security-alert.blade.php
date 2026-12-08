<x-mail::message>
# Website security alert

{{ $eventLabel }}

@if($isCooldown)
The cooldown expires automatically after two minutes. If it was legitimate, open the event to review and lift this cooldown while it is still active. Signing in and confirming with MFA is required.
@endif

<x-mail::button :url="$reviewUrl">
{{ $isCooldown ? 'Review or unblock' : 'Review security event' }}
</x-mail::button>

STEMMechanics
</x-mail::message>
