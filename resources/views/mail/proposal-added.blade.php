{{-- A fixed text: nothing typed into the form is repeated. The link holds only letters and digits. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Your lecture on the ERN platform</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>The ERN lecture team has added your lecture to the platform. Use this link to see it, give your permissions and send your materials.</p>
    <p><a href="{{ $link }}">Open My lectures</a></p>
    <p style="word-break: break-all;">{{ $link }}</p>
    <p>Anyone with this link can see and change this proposal. Do not forward it.</p>
    <p>If you did not expect this e-mail, write to the lecture team at {{ $team }}.</p>
    <p>Esports Research Network</p>
</body>
</html>
