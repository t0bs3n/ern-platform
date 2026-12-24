@php
    use App\Atlas\Countries;
    use App\Atlas\Methods;
    use App\Atlas\Topics;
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
                                <li><a href="{{ route('atlas.person', $person->slug) }}">{{ $person->name }}@if (filled($person->institution))<small>{{ $person->institution }}</small>@endif</a><span class="x-muted">{{ number_format($person->here) }}<span class="x-vh"> {{ $person->here === 1 ? 'work' : 'works' }}</span></span></li>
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
                @include('atlas._works')
            @endif
        </section>

        @include('atlas._plain')
    </div>
@endsection
