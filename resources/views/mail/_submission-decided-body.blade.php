{{-- The body of the decision e-mail (R5-10), shared by the e-mail and by the preview in the decision form. A fixed text: nothing
     typed is repeated. $link is null in the preview, which shows a placeholder instead. Everything goes through {{ }}. --}}
<p>Hello,</p>
<p>The final editor has decided on your abstract {{ $reference }} for {{ $conference }}.</p>
<p>Decision: {{ $result }}.@if ($due !== null) The revised abstract is due on {{ $due }}.@endif</p>
<p>{{ $hasFeedback ? 'Read the feedback from the editor on your submission page:' : 'Your submission page shows the decision:' }}</p>
@if ($link !== null)
<p style="word-break: break-all;"><a href="{{ $link }}">{{ $link }}</a></p>
@else
<p>[A new private link to the submission page, made when the e-mail is sent]</p>
@endif
<p>This link replaces the one you had before. Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.</p>
<p>Esports Research Network</p>
