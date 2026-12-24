@extends('layouts.site', ['nav' => 'atlas', 'title' => 'Who studies it?'])

@php use App\Http\Controllers\AtlasPeopleController; @endphp

@section('content')
    <div class="container-ern content-wrap x-stack x-atlas-part">
        <div>
            <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('atlas') }}">Atlas</a></li><li aria-current="page">Who studies it?</li></ol></nav>
            <h1>Who studies it?</h1>
            <p class="x-lead x-muted">People and their co-authors. People with at least four works in the atlas. The number says nothing about quality.</p>
            <p><a class="btn btn-outline x-btn-sm" href="{{ route('atlas') }}#people">Show it in the drawing</a></p>
        </div>
        <form method="get" action="{{ route('atlas.people') }}" class="x-row" role="search">
            <label for="people-q">Name</label>
            <input class="x-input" style="flex:1 1 14rem;max-width:24rem" id="people-q" name="q" type="search" value="{{ $q }}" maxlength="100" autocomplete="off">
            <button type="submit" class="btn btn-primary x-btn-sm">Search</button>
            @if ($q !== '' || $letter !== '')
                <a href="{{ route('atlas.people') }}">Show everybody</a>
            @endif
        </form>
        <nav aria-label="Family names by letter">
            <ul class="x-atlas-letters">
                @foreach ([...range('a', 'z'), AtlasPeopleController::OTHER] as $one)
                    <li>@if (in_array($one, $letters, true))<a href="{{ route('atlas.people', ['letter' => $one]) }}"@if ($one === $letter) aria-current="page"@endif>{{ ucfirst($one) }}</a>@else<span class="x-muted">{{ ucfirst($one) }}</span>@endif</li>
                @endforeach
            </ul>
        </nav>
        @if ($people->isEmpty())
            <p class="x-empty">Nobody found. Only people with at least four works in the atlas are listed here.</p>
        @else
            <ul class="x-atlas-counts">
                @foreach ($people as $person)
                    <li><a href="{{ route('atlas.person', $person->slug) }}">{{ $person->name }}@if (filled($person->institution))<small>{{ $person->institution }}</small>@endif</a><span class="x-muted">{{ number_format($person->public_works) }} works</span></li>
                @endforeach
            </ul>
            @if ($people->hasPages())
                <nav class="news-pagination" aria-label="Pages of people">
                    @if (! $people->onFirstPage())<a class="page-numbers" href="{{ $people->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $people->currentPage() }}</span>
                    @if ($people->hasMorePages())<a class="page-numbers" href="{{ $people->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
        @include('atlas._plain')
    </div>
@endsection
