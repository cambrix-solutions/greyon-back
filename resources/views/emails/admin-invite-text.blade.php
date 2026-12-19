GREYON
Always on, always home

You're invited
@if ($inviteeName)

Hello {!! $inviteeName !!},
@endif

@if ($inviterName)
{!! $inviterName !!} invited you to the Greyon admin panel.
@else
You were invited to the Greyon admin panel.
@endif
@if ($seatNames !== [])

Seat: {!! implode(', ', $seatNames) !!}
@endif
@if ($locationNames !== [])
Destination: {!! implode(', ', $locationNames) !!}
@endif
@if ($hotelNames !== [])
Hotel: {!! implode(', ', $hotelNames) !!}
@endif

Accept invitation:
{!! $inviteUrl !!}

Sign in with Google using this exact email address: {!! $inviteeEmail !!}. Other Google accounts are refused.

@if ($expiresOn)
This invitation works once and expires on {!! $expiresOn !!}.
@else
This invitation works once.
@endif

--
Greyon
This is a no-reply message from Greyon. Please do not reply to this email.
If you didn't expect this invitation, you can ignore it.
