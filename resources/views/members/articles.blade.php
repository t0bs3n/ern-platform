@extends('layouts.site', ['nav' => 'members', 'title' => 'New articles'])

@section('content')
    <div class="container-ern content-wrap x-stack">
        <h1 style="font-size:1.75rem">New articles</h1>

        @include('members._tabs', ['active' => 'articles', 'newArticlesCount' => $newArticlesCount, 'pressCount' => $pressCount])

        <div class="x-stack" style="gap:1rem">
            <p class="x-small x-muted x-lead" style="margin:0">{{ $newArticlesCount }} {{ $newArticlesCount === 1 ? 'article' : 'articles' }} since {{ $since->format('j F Y') }}, picked up automatically from Crossref, OpenAlex and PubMed. A click opens the entry in the database.</p>

            @if ($articles->isEmpty())
                <div class="x-empty">No new articles in the last 60 days.</div>
            @else
                <ul class="x-list">
                    @foreach ($articles as $publication)
                        <li class="x-item"><div class="x-item-row"><a class="x-item-main" href="{{ url('/database/'.$publication->slug) }}"><span class="x-item-meta">{{ $publication->venue !== '' ? \Illuminate\Support\Str::before($publication->venue, ',').' · ' : '' }}added {{ $publication->added_at->format('j F Y') }}</span><span class="x-item-title">{{ $publication->title }}</span><span class="x-item-by">{{ $publication->authors }}</span>@if ($publication->open_access)<span class="x-item-tags"><span class="x-tag x-grey">Open access</span></span>@endif</a><span class="x-item-side"><x-icon name="arrow" /></span></div></li>
                    @endforeach
                </ul>
                @if ($articles->hasPages())
                    <nav class="news-pagination" aria-label="Article pages">
                        @if (! $articles->onFirstPage())
                            <a class="page-numbers" href="{{ $articles->previousPageUrl() }}" rel="prev">Newer articles</a>
                        @endif
                        @if ($articles->hasMorePages())
                            <a class="page-numbers" href="{{ $articles->nextPageUrl() }}" rel="next">Older articles</a>
                        @endif
                    </nav>
                @endif
            @endif
        </div>
    </div>
@endsection
