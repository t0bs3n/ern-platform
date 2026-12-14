{{-- A fixed text: nothing typed into the form is repeated (see submission-received). The link holds only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $conference }}: your draft is saved</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>A draft abstract for {{ $conference }} was saved with this e-mail address.</p>
    <p>Open your draft to continue: <a href="{{ $link }}">Open my draft</a></p>
    <p style="word-break: break-all;">{{ $link }}</p>
    <p>The link brings you back to your draft until the deadline on {{ $deadline }}. Drafts that were not submitted are deleted 30 days after the deadline.</p>
    <p>Anyone with this link can change your draft. Do not forward it.</p>
    <p>If you did not save a draft, ignore this e-mail or write to {{ $team }} and we delete it.</p>
    <p>Esports Research Network</p>
</body>
</html>
