Hello,

A new link to your submission page was requested for this e-mail address on the website of the Esports Research Network.

@foreach ($links as $link)
{{ $link['conference'] }}, {{ $link['reference'] ?? 'Draft' }}:
{{ $link['url'] }}

@endforeach
Links you received earlier no longer work.

@if (count($links) > 1)
Anyone with these links can see your submissions and, for a draft or a revision, change them. Do not forward them.
@else
Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.
@endif

If you did not ask for a new link, nothing else has changed. Use {{ count($links) > 1 ? 'the new links' : 'the new link' }} from now on. Questions? Write to {{ $team }}.

Esports Research Network
