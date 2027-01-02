{{-- A fixed text: no title, name, feedback, note or private link (R3-19, decided by Tobi on 8 December 2026). --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>News about your lecture proposal</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>{{ $sentence }}</p>
    @if ($status !== null)
        <p>The status of your proposal is now: {{ $status }}.</p>
    @endif
    <p>Open “My lectures” with the newest link we sent you, or from the member area if you are a member.</p>
    <p>If you lost that link, open <a href="{{ $page }}">{{ $page }}</a> and press “Send me my link again”.</p>
    <p>Questions? Write to the lecture team at {{ $team }}.</p>
    <p>Esports Research Network</p>
</body>
</html>
