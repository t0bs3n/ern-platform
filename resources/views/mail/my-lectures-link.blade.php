{{-- A fixed text: no title, name or typed text is repeated (see proposal-received). The links hold only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Your new link to My lectures</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>A new link to “My lectures” was requested for this e-mail address on the website of the Esports Research Network.</p>
    @foreach ($links as $link)
        <p>Proposal sent on {{ $link['sent_on'] }}: <a href="{{ $link['url'] }}">Open My lectures</a></p>
        <p style="word-break: break-all;">{{ $link['url'] }}</p>
    @endforeach
    <p>Links you received earlier no longer work.</p>
    <p>{{ count($links) > 1 ? 'Anyone with these links can see and change your proposals. Do not forward them.' : 'Anyone with this link can see and change this proposal. Do not forward it.' }}</p>
    <p>If you did not ask for a new link, nothing else has changed. Use {{ count($links) > 1 ? 'the new links' : 'the new link' }} from now on. Questions? Write to the lecture team at {{ $team }}.</p>
    <p>Esports Research Network</p>
</body>
</html>
