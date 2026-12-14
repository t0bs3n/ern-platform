{{-- A fixed text: no title, reference number, name or institution of the submission (see ReviewRequested). --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $conference }}: please review an abstract</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>You have been asked to review an abstract for {{ $conference }}.</p>
    <p>Sign in and open My reviews to read it: <a href="{{ $link }}">My reviews</a></p>
    <p style="word-break: break-all;">{{ $link }}</p>
    <p>If you cannot review it, for example because of a conflict of interest, you can hand it back on that page.</p>
    <p>Esports Research Network</p>
</body>
</html>
