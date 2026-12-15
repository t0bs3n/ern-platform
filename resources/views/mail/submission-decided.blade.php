{{-- A fixed text: nothing typed into the form or the review is repeated (see submission-received). --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $conference }}: decision on your abstract {{ $reference }}</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329;">
    @include('mail._submission-decided-body', ['conference' => $conference, 'reference' => $reference, 'result' => $result, 'due' => $due, 'hasFeedback' => $hasFeedback, 'link' => $link])
</body>
</html>
