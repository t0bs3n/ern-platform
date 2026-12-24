@php use App\Support\Xml; @endphp
{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
    <channel>
        <title>ERN Database: {{ Xml::text($query->label()) }}</title>
        <link>{{ route('database.index', $query->toParams()) }}</link>
        <atom:link href="{{ route('feed.database', $query->toParams()) }}" rel="self" type="application/rss+xml" />
        <description>New entries in the Esports Research Database: {{ Xml::text($query->label()) }}.</description>
        <language>en</language>
@if ($entries->isNotEmpty())
        <lastBuildDate>{{ $entries->first()->added_at->toRssString() }}</lastBuildDate>
@endif
@foreach ($entries as $entry)
        <item>
            <title>{{ Xml::text($entry->title) }}</title>
            <link>{{ route('database.show', $entry->slug) }}</link>
            <guid isPermaLink="true">{{ route('database.show', $entry->slug) }}</guid>
            <pubDate>{{ $entry->added_at->toRssString() }}</pubDate>
            <description>{{ Xml::text($entry->authors).($entry->venue !== '' ? ' · '.Xml::text($entry->venue) : '') }}</description>
@foreach ($entry->topicKeys() as $key)
            <category>{{ Xml::text(\App\Atlas\Topics::label($key)) }}</category>
@endforeach
        </item>
@endforeach
    </channel>
</rss>
