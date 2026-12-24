{{-- A fixed text: nothing typed into the form is repeated (see proposal-received). The link holds only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $conference }}: your abstract {{ $reference }} is submitted</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>Thank you. An abstract for {{ $conference }} was submitted with this e-mail address. Its reference number is {{ $reference }}.</p>
    @if ($memberPage ?? false)
        <p>You find your submission in your member area. The link from your draft e-mail keeps working.</p>
        <p>Open your submission page (you sign in first): <a href="{{ $link }}">Open my submission page</a></p>
        <p style="word-break: break-all;">{{ $link }}</p>
    @else
        <p>Open your submission page to follow the review: <a href="{{ $link }}">Open my submission page</a></p>
        <p style="word-break: break-all;">{{ $link }}</p>
        <p>Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.</p>
    @endif
    <p>If you did not submit an abstract, ignore this e-mail or write to {{ $team }} and we delete it.</p>
    <p>Esports Research Network</p>
</body>
</html>
