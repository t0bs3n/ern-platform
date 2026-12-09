Hello,

@if (($reason ?? 'requested') === 'renewed')
The ERN lecture team made a new link to “My lectures” for your lecture proposal.
@elseif (($reason ?? 'requested') === 'address')
The ERN lecture team changed the e-mail address of your lecture proposal to this address, on request.
@else
A new link to “My lectures” was requested for this e-mail address on the website of the Esports Research Network.
@endif

@foreach ($links as $link)
Proposal sent on {{ $link['sent_on'] }}:
{{ $link['url'] }}

@endforeach
@if (($reason ?? 'requested') !== 'address')
Links you received earlier no longer work.

@endif
@if (count($links) > 1)
Anyone with these links can see and change your proposals. Do not forward them.
@else
Anyone with this link can see and change this proposal. Do not forward it.
@endif

@if (($reason ?? 'requested') === 'renewed')
Questions? Write to the lecture team at {{ $team }}.
@elseif (($reason ?? 'requested') === 'address')
If you did not expect this e-mail, write to the lecture team at {{ $team }}.
@else
If you did not ask for a new link, nothing else has changed. Use {{ count($links) > 1 ? 'the new links' : 'the new link' }} from now on. Questions? Write to the lecture team at {{ $team }}.
@endif

Esports Research Network
