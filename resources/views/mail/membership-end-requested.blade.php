<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>A member has left ERN</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    <p>A member has left ERN with "End my membership" on the platform:</p>
    <p>{{ $member->full_name }}<br>{{ $member->email }}<br>Member since {{ $member->approved_at?->format('j F Y') ?? 'unknown' }}</p>
    <p>Leaving needs no agreement and has no notice period (§ 6 of the statutes). Confirm it to the member by replying to this e-mail. Then end the membership in the admin area within one month: Members, open the member, "End membership". The platform has not deleted anything yet.</p>
    <p>Esports Research Network</p>
</body>
</html>
