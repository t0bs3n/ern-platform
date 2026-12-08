{{-- A fixed text: no title, name or typed text is repeated (see proposal-received). The links hold only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Your new link to My lectures</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    @if (($reason ?? 'requested') === 'renewed')
        <p>The ERN lecture team made a new link to “My lectures” for your lecture proposal.</p>
    @elseif (($reason ?? 'requested') === 'address')
        <p>The ERN lecture team changed the e-mail address of your lecture proposal to this address, on request.</p>
    @else
        <p>A new link to “My lectures” was requested for this e-mail address on the website of the Esports Research Network.</p>
    @endif
    @foreach ($links as $link)
        <p>Proposal sent on {{ $link['sent_on'] }}: <a href="{{ $link['url'] }}">Open My lectures</a></p>
        <p style="word-break: break-all;">{{ $link['url'] }}</p>
    @endforeach
    @if (($reason ?? 'requested') !== 'address')
        <p>Links you received earlier no longer work.</p>
    @endif
    <p>{{ count($links) > 1 ? 'Anyone with these links can see and change your proposals. Do not forward them.' : 'Anyone with this link can see and change this proposal. Do not forward it.' }}</p>
    @if (($reason ?? 'requested') === 'renewed')
        <p>Questions? Write to the lecture team at {{ $team }}.</p>
    @elseif (($reason ?? 'requested') === 'address')
        <p>If you did not expect this e-mail, write to the lecture team at {{ $team }}.</p>
    @else
        <p>If you did not ask for a new link, nothing else has changed. Use {{ count($links) > 1 ? 'the new links' : 'the new link' }} from now on. Questions? Write to the lecture team at {{ $team }}.</p>
    @endif
    <p>Esports Research Network</p>
</body>
</html>
