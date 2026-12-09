<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $test ? '[Test] ' : '' }}{{ $mailSubject }}</title></head>
<body>
    @include('mail._member-mailing-body', ['html' => $html])
</body>
</html>
