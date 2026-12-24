{{-- A fixed text: no title, name or typed text is repeated (R5-13). The link holds only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $conference }}: a new link to your submission {{ $reference }}</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    @if ($reason === 'address')
        <p>The conference team changed the e-mail address of your submission {{ $reference }} for {{ $conference }} to this address, on request.</p>
    @else
        <p>The conference team made a new link to the page of your submission {{ $reference }} for {{ $conference }}.</p>
    @endif
    <p><a href="{{ $url }}">Open my submission page</a></p>
    <p style="word-break: break-all;">{{ $url }}</p>
    @if ($reason !== 'address')
        <p>Links you received earlier no longer work.</p>
    @endif
    <p>Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.</p>
    @if ($reason === 'address')
        <p>If you did not expect this e-mail, write to {{ $team }}.</p>
    @else
        <p>Questions? Write to {{ $team }}.</p>
    @endif
    <p>Esports Research Network</p>
</body>
</html>
