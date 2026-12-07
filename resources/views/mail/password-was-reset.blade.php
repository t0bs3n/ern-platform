<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>A new password was set for your account</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello {{ $member->first_name }},</p>
    <p>A new password was set for your ERN account on {{ $at->utc()->format('j F Y') }} at {{ $at->utc()->format('H:i') }} UTC.</p>
    <p>If this was not you, write to board@esportsresearch.net.</p>
    <p>Esports Research Network</p>
</body>
</html>
