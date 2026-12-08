Hello,

A new link to “My lectures” was requested for this e-mail address on the website of the Esports Research Network.

@foreach ($links as $link)
Proposal sent on {{ $link['sent_on'] }}:
{{ $link['url'] }}

@endforeach
Links you received earlier no longer work.

@if (count($links) > 1)
Anyone with these links can see and change your proposals. Do not forward them.
@else
Anyone with this link can see and change this proposal. Do not forward it.
@endif

If you did not ask for a new link, nothing else has changed. Use {{ count($links) > 1 ? 'the new links' : 'the new link' }} from now on. Questions? Write to the lecture team at {{ $team }}.

Esports Research Network
