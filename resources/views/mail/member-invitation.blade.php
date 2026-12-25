<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Your account on the new ERN platform</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p><strong>Your account on the new ERN platform</strong></p>
    <p>Hello {{ $member->first_name }},</p>
    <p>ERN has a new platform at esportsresearch.net, and your membership has moved there. Choose a password to open the member area.</p>
    <p><a href="{{ $url }}" style="color: #8f3a7f;">Set your password</a></p>
    <p style="word-break: break-word; overflow-wrap: anywhere;">If the link does not open, copy this address into your browser:<br>{{ $url }}</p>
    <p>The link works for {{ $days }} days and only once. If it has expired, open it anyway and ask for a new one. You can also use "Forgot your password?" on the sign-in page.</p>
    <p>You are not shown in the member directory until you switch it on under "My details".</p>
    <p>Questions? Write to board@esportsresearch.net.</p>
    <p>Esports Research Network</p>
</body>
</html>
