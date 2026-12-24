{{-- A fixed text: no title, name or typed text is repeated (see submission-received). The links hold only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ count($links) > 1 ? 'Your new links to My submission' : 'Your new link to My submission' }}</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>A new link to your submission page was requested for this e-mail address on the website of the Esports Research Network.</p>
    @foreach ($links as $link)
        <p>{{ $link['conference'] }}, {{ $link['reference'] ?? 'Draft' }}: <a href="{{ $link['url'] }}">Open my submission page</a></p>
        <p style="word-break: break-all;">{{ $link['url'] }}</p>
    @endforeach
    <p>Links you received earlier no longer work.</p>
    <p>{{ count($links) > 1 ? 'Anyone with these links can see your submissions and, for a draft or a revision, change them. Do not forward them.' : 'Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.' }}</p>
    <p>If you did not ask for a new link, nothing else has changed. Use {{ count($links) > 1 ? 'the new links' : 'the new link' }} from now on. Questions? Write to {{ $team }}.</p>
    <p>Esports Research Network</p>
</body>
</html>
