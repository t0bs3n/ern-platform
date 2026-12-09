<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $mailSubject }}</title></head>
<body>
    @include('mail._assembly-invitation-body', ['when' => $when, 'place' => $place, 'videoLink' => $videoLink, 'agenda' => $agenda, 'topics' => $topics, 'memberUrl' => $memberUrl, 'board' => $board])
</body>
</html>
