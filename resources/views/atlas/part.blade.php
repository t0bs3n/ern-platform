@php
    use App\Atlas\Countries;
    use App\Atlas\Methods;
    use App\Atlas\ShortAuthors;
    use App\Atlas\Topics;
    use App\Models\Publication;
    $count = number_format($numbers['works']).' '.($numbers['works'] === 1 ? 'work' : 'works');
    $title = $kind === 'country' ? 'Esports research: '.$name : $name;
    // No article is needed this way: "in the United States", but "in Germany".
    $summary = $name.': '.$count.' on esports '.($kind === 'country' ? 'by authors in this country' : 'about this '.$kind).', with the main '.($kind === 'topic' ? 'themes' : 'topics').', methods, countries and people.';
    $page = $works->currentPage();
    $parent = $kind === 'theme' ? Topics::topicOfTheme($key) : null;
@endphp
@extends('layouts.site', ['nav' => 'atlas', 'title' => $title.($page > 1 ? ', page '.$page : ''), 'description' => $summary])

@push('head')
    <link rel="canonical" href="{{ $page > 1 ? $works->url($page) : url()->current() }}">
@endpush

@section('content')
    <div class="container-ern content-wrap x-stack x-atlas-part">
        <div>
            <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('atlas') }}">Atlas</a></li>@if ($parent)<li><a href="{{ route('atlas.topic', $parent) }}">{{ Topics::short($parent) }}</a></li>@endif<li aria-current="page">{{ ['topic' => 'Topic', 'theme' => 'Theme', 'country' => 'Country'][$kind] }}</li></ol></nav>
            <h1>{{ $title }}</h1>
            @if ($about)
                <p class="x-lead x-muted">{{ $about }}</p>
            @endif
            <p><strong>{{ $count }}</strong>@if ($numbers['works'] > 0), {{ (int) round($numbers['recent'] / $numbers['works'] * 100) }}% since {{ $recent }}. {{ number_format($numbers['reviewed']) }} {{ $numbers['reviewed'] === 1 ? 'is' : 'are' }} reviewed.@endif</p>
            <p class="x-row"><a class="btn btn-outline x-btn-sm" href="{{ route('atlas') }}#{{ $drawing }}">Show it in the drawing</a>@if ($kind === 'topic') <a class="btn btn-outline x-btn-sm" href="{{ route('database.index', ['topic' => $key]) }}">Search in the Database</a>@endif</p>
        </div>

        @if ($numbers['works'] > 0)
            <div class="x-atlas-about">
                @include('atlas._counts', ['title' => 'Topics', 'rows' => $topics, 'label' => Topics::short(...), 'link' => fn ($one) => route('atlas.topic', $one)])
                @include('atlas._counts', ['title' => $kind === 'theme' ? 'Themes it is met with' : 'Themes', 'rows' => $themes, 'label' => Topics::themeLabel(...), 'link' => fn ($one) => route('atlas.theme', $one)])
                @include('atlas._counts', ['title' => 'Methods', 'rows' => $methods, 'label' => Methods::label(...), 'link' => null])
                @include('atlas._counts', ['title' => $kind === 'country' ? 'Publishes with' : 'Countries', 'rows' => $countries, 'label' => Countries::label(...), 'link' => fn ($one) => route('atlas.country', strtolower($one))])
                @if ($people->isNotEmpty())
                    <section>
                        <h2 class="x-atlas-h">Most works by</h2>
                        <ul class="x-atlas-counts">
                            @foreach ($people as $person)
                                <li><span>{{ $person->name }}@if (filled($person->institution))<small>{{ $person->institution }}</small>@endif</span><span class="x-muted">{{ number_format($person->here) }}<span class="x-vh"> {{ $person->here === 1 ? 'work' : 'works' }}</span></span></li>
                            @endforeach
                        </ul>
                        <p class="x-small x-muted">People with at least four works in the atlas. The number says nothing about quality.</p>
                    </section>
                @endif
            </div>
        @endif

        <section>
            <h2 class="x-atlas-h">The works</h2>
            @if ($numbers['works'] === 0)
                <p class="x-empty">No work yet.</p>
            @else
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
            @endif
        </section>

        @include('atlas._plain')
    </div>
@endsection
