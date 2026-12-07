<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $given ? 'The admin role was given to an account' : 'The admin role was removed from an account' }}</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>Hello,</p>
    <p>The admin role on the ERN platform was {{ $given ? 'given to' : 'removed from' }} {{ $member->full_name }} on {{ $at->utc()->format('j F Y') }} at {{ $at->utc()->format('H:i') }} UTC.</p>
    <p>You receive this because you are an admin, or because it is your account.</p>
    <p>If you expected this change, there is nothing to do. If not, write to board@esportsresearch.net at once.</p>
    <p>Esports Research Network</p>
</body>
</html>
