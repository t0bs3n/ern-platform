@extends('layouts.site', ['nav' => 'database', 'title' => $publication->title, 'description' => $publication->summary ?: \Illuminate\Support\Str::limit($publication->authors.' ('.$publication->year.'). '.$publication->venue, 150)])

@php
    use App\Database\Citation;
    use App\Http\Controllers\DatabaseController;
    use App\Models\Publication;
    $id = 'pub-'.$publication->id;
    $surnames = Citation::surnames($publication);
    $inLists = $publication->readingLists()->published()->orderBy('position')->get();
@endphp

@push('head')
    <link rel="canonical" href="{{ route('database.show', $publication->slug) }}">
@endpush

@section('content')
    <div class="container-ern content-wrap x-abstract">
        <ol class="x-crumbs" aria-label="Breadcrumb"><li><a href="{{ route('database.index') }}">Database</a></li><li aria-current="page">{{ $publication->typeLabel() }}</li></ol>
        <div class="x-cols">
            <article>
                <p class="x-small x-muted" style="margin-bottom:.5rem">{{ $publication->typeLabel() }} · {{ $publication->year }} · {{ $publication->venue }}</p>
                <h1>{{ $publication->title }}</h1>
                <p class="x-muted x-lead">{{ $publication->authors }}</p>
                <div class="x-item-tags" style="margin-bottom:1.25rem">
                    @if ($publication->topic)
                        <span class="x-tag x-grey">{{ $publication->topic }}</span>
                    @endif
                    @if ($publication->open_access)
                        <span class="x-tag x-grey">Open access</span>
                    @endif
                    <span class="x-tag x-grey">{{ Publication::LANGUAGES[$publication->language] ?? strtoupper($publication->language) }}</span>
                </div>
                @if ($publication->summary)
                    <p>{{ $publication->summary }}</p>
                @endif

                <h2 style="font-size:1.0625rem;margin:1.5rem 0 .5rem">Cite this publication</h2>
                <p class="x-cite" id="{{ $id }}-cite">{{ Citation::apa($publication) }}</p>
                <div class="x-row" style="margin:.75rem 0">
                    <button type="button" class="btn btn-primary x-btn-sm" data-copy="{{ $id }}-cite" data-copied="Citation copied" data-blocked="Copying is blocked here. Select the citation and copy it." hidden>Copy citation</button>
                    @if ($publication->publisherUrl())
                        <a class="btn btn-outline x-btn-sm" href="{{ $publication->publisherUrl() }}" rel="noopener noreferrer" target="_blank">Open at the publisher<span class="x-vh"> (opens in a new tab)</span></a>
                    @endif
                </div>
                <details class="x-details">
                    <summary>BibTeX</summary>
                    <pre class="x-cite x-pre" id="{{ $id }}-bib">{{ Citation::bibtex($publication) }}</pre>
                    <button type="button" class="btn btn-outline x-btn-sm" data-copy="{{ $id }}-bib" data-copied="BibTeX entry copied. It is also shown above." data-blocked="The BibTeX entry is shown above. Select it and copy it." hidden>Copy BibTeX</button>
                </details>
            </article>

            <aside class="x-stack" style="gap:1rem">
                <div class="x-card" id="keep">
                    <h2 class="x-card-h">Keep and share</h2>
                    <div class="x-stack" style="gap:.625rem;align-items:flex-start">
                        @include('database._save', ['publication' => $publication, 'variant' => 'page'])
                        <span hidden id="{{ $id }}-link">{{ route('database.show', $publication->slug) }}</span>
                        <button type="button" class="btn btn-outline x-btn-sm" data-copy="{{ $id }}-link" data-copied="The link is copied." data-blocked="Copying is blocked here. Copy the address from the address bar." hidden>Copy the link to this page</button>
                    </div>
                </div>
                @if ($surnames || $inLists->isNotEmpty())
                    <div class="x-card">
                        <h2 class="x-card-h">More like this</h2>
                        @if ($surnames)
                            <p class="x-small" style="margin-bottom:.5rem"><span class="x-muted">By </span>@foreach ($surnames as $name)<a href="{{ route('database.index', ['author' => $name]) }}">{{ $name }}</a>@if (! $loop->last), @endif
@endforeach</p>
                        @endif
                        @if ($inLists->isNotEmpty())
                            <p class="x-small" style="margin:0"><span class="x-muted">In the reading list </span>@foreach ($inLists as $readingList)<a href="{{ route('database.list', $readingList->slug) }}">{{ $readingList->name }}</a>@if (! $loop->last), @endif
@endforeach</p>
                        @endif
                    </div>
                @endif
                <div class="x-card">
                    <h2 class="x-card-h">About this entry</h2>
                    <dl class="x-facts x-small x-facts-narrow" style="margin-bottom:.75rem">
                        <div><dt>Type</dt><dd>{{ $publication->typeLabel() }}, published</dd></div>
                        <div><dt>Details from</dt><dd>{{ DatabaseController::sourceLabel($publication->source) }}</dd></div>
                        <div><dt>Summary</dt><dd>{{ $publication->summary ? 'Written by the ERN database team' : 'None' }}</dd></div>
                        <div><dt>Added</dt><dd>{{ $publication->added_at ? $publication->added_at->format('j F Y') : 'With the first import' }}</dd></div>
                        @if ($publication->checked_at)
                            <div><dt>Last checked</dt><dd>{{ $publication->checked_at->format('F Y') }}</dd></div>
                        @endif
                    </dl>
                    {{-- R2-14: "Report a problem with this entry" goes here. --}}
                </div>
            </aside>
        </div>
    </div>
@endsection
