@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Compare | Duplicates | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'duplicates'])
    <div>
        <h2 class="x-h2">Compare two entries</h2>
        @if ($refusal)
            <p class="x-small" role="status">{{ $refusal }}</p>
        @endif
        <div class="x-two">
            @foreach ([[$first, $second, $firstStats], [$second, $first, $secondStats]] as [$entry, $other, $stats])
                <div class="x-card">
                    <h3 class="x-card-h">{{ $entry->title }}</h3>
                    <dl class="x-facts x-small">
                        <div><dt>Authors</dt><dd>{{ $entry->authors }}</dd></div>
                        <div><dt>Year</dt><dd>{{ $entry->year }}</dd></div>
                        <div><dt>Type</dt><dd>{{ $entry->typeLabel() }}</dd></div>
                        <div><dt>Journal</dt><dd>{{ $entry->venue !== '' ? $entry->venue : 'None' }}</dd></div>
                        <div><dt>DOI</dt><dd>{{ $entry->doi ?? 'None' }}</dd></div>
                        <div><dt>Address</dt><dd>{{ $entry->url ?: 'None' }}</dd></div>
                        <div><dt>Language</dt><dd>{{ \App\Models\Publication::LANGUAGES[$entry->language] ?? $entry->language }}</dd></div>
                        <div><dt>Topics</dt><dd>{{ implode(', ', array_map(\App\Atlas\Topics::label(...), $entry->topicKeys())) ?: 'None' }}</dd></div>
                        <div><dt>Themes</dt><dd>{{ implode(', ', array_map(\App\Atlas\Topics::themeLabel(...), $entry->themeKeys())) ?: 'None' }}</dd></div>
                        <div><dt>Method</dt><dd>{{ \App\Atlas\Methods::label((string) $entry->method) ?? 'Not known' }}</dd></div>
                        <div><dt>Countries of the authors</dt><dd>{{ implode(', ', array_map(\App\Atlas\Countries::label(...), $entry->countryCodes())) ?: 'Not known' }}</dd></div>
                        <div><dt>Citations</dt><dd>{{ $entry->citations ?? 'Not known' }}</dd></div>
                        <div><dt>Review</dt><dd>{{ $entry->review === \App\Models\Publication::REVIEWED ? 'Reviewed' : 'Not reviewed yet' }}</dd></div>
                        <div><dt>Open access</dt><dd>{{ $entry->open_access ? 'Yes' : 'No' }}</dd></div>
                        <div><dt>Summary</dt><dd>{{ $entry->summary ?: 'None' }}</dd></div>
                        <div><dt>Keywords</dt><dd>{{ $entry->keywords ?: 'None' }}</dd></div>
                        <div><dt>Abstract</dt><dd>{{ filled($entry->abstract) ? \Illuminate\Support\Str::limit($entry->abstract, 300) : 'None' }}</dd></div>
                        <div><dt>Details from</dt><dd>{{ \App\Http\Controllers\DatabaseController::sourceLabel($entry->source) }}</dd></div>
                        <div><dt>Added</dt><dd>{{ $entry->added_at?->format('j F Y') ?? 'Not known' }}</dd></div>
                        <div><dt>Public address</dt><dd>@if ($entry->status === \App\Models\Publication::PUBLISHED)<a href="{{ route('database.show', $entry->slug) }}">/database/{{ $entry->slug }}</a>@else Not public @endif</dd></div>
                        <div><dt>Status</dt><dd>{{ ucfirst($entry->status) }}</dd></div>
                        <div><dt>Saved by</dt><dd>{{ $stats['saved'] }} {{ $stats['saved'] === 1 ? 'member' : 'members' }}</dd></div>
                        <div><dt>In</dt><dd>{{ $stats['lists'] }} reading {{ $stats['lists'] === 1 ? 'list' : 'lists' }}</dd></div>
                    </dl>
                    @unless ($refusal)
                        <a class="btn btn-primary x-btn-sm" href="{{ route('admin.database.duplicates.confirm', [$other->id, $entry->id]) }}">Keep this one<span class="x-vh">: {{ $entry->title }}</span></a>
                    @endunless
                </div>
            @endforeach
        </div>
        <p style="margin-top:1rem"><a class="x-link" href="{{ route('admin.database.duplicates') }}">Back to the duplicates</a></p>
    </div>
@endsection
