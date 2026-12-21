{{-- Everything is escaped with {{ }}: a title or a search word can hold any characters. No unescaped echo here. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>New entries in the ERN database</title></head>
<body style="font-family: system-ui, sans-serif; line-height: 1.6; color: #1f2329; overflow-wrap: anywhere; word-wrap: break-word; word-break: break-word;">
    <p>New entries in the ERN database match your saved searches.</p>
    @foreach ($sections as $section)
        <h2 style="font-size: 1.1em; margin: 1.5em 0 0.5em;">{{ $section['label'] }}</h2>
        @foreach ($section['entries'] as $entry)
            <p style="margin: 0 0 1em;">
                <a href="{{ $entry['url'] }}">{{ $entry['title'] }}</a><br>
                @if ($entry['authors'] !== '')
                    {{ $entry['authors'] }}<br>
                @endif
                {{ \App\Mail\SavedSearchDigest::detail($entry) }}
            </p>
        @endforeach
        @if ($section['more'] > 0)
            <p>and {{ $section['more'] }} more. <a href="{{ $section['searchUrl'] }}">See them in the database</a></p>
        @endif
    @endforeach
    <p style="font-size: 0.9em; color: #555;">{{ \App\Mail\SavedSearchDigest::FOOTER_REASON }}</p>
    <p style="font-size: 0.9em; color: #555;">Change how often in your saved library: <a href="{{ $libraryUrl }}">{{ $libraryUrl }}</a>. Stop all these e-mails: <a href="{{ $stopUrl }}">{{ $stopUrl }}</a>.</p>
    <p>Esports Research Network</p>
</body>
</html>
