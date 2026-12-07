<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>A backup of the ERN platform failed</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>A backup of the ERN platform at {{ $host }} failed on {{ $at->utc()->format('j F Y') }} at {{ $at->utc()->format('H:i') }} UTC.</p>
    <p>The step that failed: {{ $step }}.</p>
    <p>The System page in the admin area shows the newest backup. Please tell the person who maintains the platform. The details are in the technical log on the server.</p>
    <p>You receive this because you are an admin.</p>
    <p>Esports Research Network</p>
</body>
</html>
