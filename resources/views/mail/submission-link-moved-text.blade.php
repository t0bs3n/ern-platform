Hello,

@if ($reason === 'address')
The conference team changed the e-mail address of your submission {{ $reference }} for {{ $conference }} to this address, on request.
@else
The conference team made a new link to the page of your submission {{ $reference }} for {{ $conference }}.
@endif

{{ $url }}

@if ($reason !== 'address')
Links you received earlier no longer work.

@endif
Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.

@if ($reason === 'address')
If you did not expect this e-mail, write to {{ $team }}.
@else
Questions? Write to {{ $team }}.
@endif

Esports Research Network
