{{-- The works of a topic, theme, country or person, a page at a time ($works). --}}
@php
    use App\Atlas\ShortAuthors;
    use App\Models\Publication;
    $page = $works->currentPage();
@endphp
<p class="x-small x-muted">Most cited first.</p>
<ul class="x-list">
    @foreach ($works as $work)
        @php $published = $work instanceof Publication; @endphp
        <li class="x-item">
            <a class="x-item-title" href="{{ $published ? route('database.show', $work->slug) : route('conferences.abstract', [$work->conference->slug, $work->id]) }}">{{ $work->title }}</a>
            <p class="x-small x-muted" style="margin:.25rem 0 0">{{ implode(', ', array_filter($published
                ? [ShortAuthors::ofLine((string) $work->authors), $work->year ?? 'no year', $work->venue]
                : [ShortAuthors::ofNames($work->authors ?? []), $work->conference->start_date?->year ?? 'no year', $work->conference->name], filled(...))) }}@if ($published && $work->citations). Cited {{ number_format($work->citations) }} {{ $work->citations === 1 ? 'time' : 'times' }}@endif</p>
            @if ($published && $work->awaitsReview())
                <span class="x-item-tags"><span class="x-tag x-grey">Not reviewed yet</span></span>
            @endif
        </li>
    @endforeach
</ul>
@if ($works->hasPages())
    <nav class="news-pagination" aria-label="Pages of works">
        @if (! $works->onFirstPage())<a class="page-numbers" href="{{ $page === 2 ? url()->current() : $works->previousPageUrl() }}" rel="prev">Previous</a>@endif
        <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $page }}</span>
        @if ($works->hasMorePages())<a class="page-numbers" href="{{ $works->nextPageUrl() }}" rel="next">Next</a>@endif
    </nav>
@endif
