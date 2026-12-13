@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name.': '.($abstractCount > 0 ? 'Book as PDF' : 'Book of Abstracts'), 'description' => 'The Book of Abstracts of '.$conference->name.' as a PDF.'])

@if (! empty($viewer))
    {{-- The viewer script (R4-32): only for a stored file. A module, so a browser without modules skips it and keeps the button. --}}
    @push('head')
        <script type="module" src="{{ asset('js/pdf-viewer.js') }}?v={{ @filemtime(public_path('js/pdf-viewer.js')) ?: 0 }}"></script>
    @endpush
@endif

@section('content')
    @include('conferences._past-head', ['active' => 'book'])
    {{-- The panel id and the button class stay the same: the viewer (R4-32) sits above the button and is removed when it fails. --}}
    <div class="container-ern content-wrap x-stack" role="tabpanel" id="book">
        <h2 class="x-vh">{{ $abstractCount > 0 ? 'Book as PDF' : 'Book of Abstracts' }} of {{ $conference->name }}</h2>
        @if (! empty($viewer))
            {{-- Hidden until the script runs; without scripts only the button below shows. Addresses are root-relative on purpose (see App\Conference\PdfJs). --}}
            <div class="x-pdf" id="pdf" hidden data-src="{{ $viewer['src'] }}" data-pdfjs="{{ $viewer['module'] }}" data-worker="{{ $viewer['worker'] }}"
                 data-found-many="Found on :n pages." data-found-one="Found on 1 page." data-found-none="Not found in this book."
                 data-reading="Still reading the book: page :i of :n." data-clear="Clear the search" data-more="and :n more pages"
                 data-range="This book has pages 1 to :n." data-canvas="Page :n of the Book of Abstracts" data-status="Page :n of :N" data-snippet-page="Page :n">
                <div class="x-pdf-bar">
                    <div class="x-pdf-group">
                        <button type="button" class="x-pdf-btn" id="pdf-prev" aria-label="Previous page"><x-icon name="up" /></button>
                        <form class="x-pdf-pageform" id="pdf-form" novalidate>
                            <label for="pdf-page">Page</label>
                            <input id="pdf-page" class="x-input" type="number" inputmode="numeric" min="1" max="{{ $book['pages'] ?: 1 }}" value="1">
                            <span>of <span id="pdf-total">{{ $book['pages'] ?: '' }}</span></span>
                        </form>
                        <button type="button" class="x-pdf-btn" id="pdf-next" aria-label="Next page"><x-icon name="down" /></button>
                    </div>
                    <div class="x-search x-pdf-search">
                        <x-icon name="search" />
                        <label class="x-vh" for="pdf-q">Search in this book</label>
                        <input id="pdf-q" type="search" placeholder="Search in this book" autocomplete="off">
                    </div>
                    <button type="button" class="btn btn-outline x-btn-sm" id="pdf-match" disabled>Next match</button>
                    <div class="x-pdf-group">
                        <button type="button" class="x-pdf-btn" id="pdf-zoom-out" aria-label="Zoom out"><x-icon name="minus" /></button>
                        <span class="x-pdf-zoom" id="pdf-zoom" aria-live="polite">100%</span>
                        <button type="button" class="x-pdf-btn" id="pdf-zoom-in" aria-label="Zoom in"><x-icon name="plus" /></button>
                    </div>
                </div>
                <div class="x-pdf-hits" id="pdf-hits" hidden>
                    <p class="x-filterline"><span id="pdf-found" aria-live="polite"></span><button type="button" class="x-link" id="pdf-clear">Clear the search</button></p>
                    <div id="pdf-hitlist"></div>
                </div>
                <p class="x-small x-pdf-line" id="pdf-range" role="status" aria-live="polite"></p>
                <div class="x-pdf-pages" id="pdf-pages" tabindex="0" role="region" aria-label="{{ $conference->name }} Book of Abstracts, {{ $book['pages'] ?: 'many' }} pages.">
                    <p class="x-pdf-state" id="pdf-state"><span class="x-spin" aria-hidden="true"></span>Loading the Book of Abstracts</p>
                </div>
                <p class="x-vh" id="pdf-status" aria-live="polite"></p>
            </div>
        @endif
        <div class="x-row x-between">
            @if ($book['own'])
                <span class="x-small x-muted">
                    @if ($book['pages'])
                        {{ number_format($book['pages']) }} {{ $book['pages'] === 1 ? 'page' : 'pages' }}.
                    @endif
                    @if ($book['bytes'])
                        PDF, {{ \App\Conference\BookPdf::sizeText($book['bytes']) }}.
                    @endif
                </span>
                <a class="btn btn-primary x-btn-sm x-book-open" href="{{ $book['url'] }}" target="_blank" rel="noopener"><x-icon name="book" />Open the PDF in a new tab<span class="x-vh"> (opens in a new tab)</span></a>
            @else
                <span></span>
                <a class="btn btn-primary x-btn-sm x-book-open" href="{{ $book['url'] }}" target="_blank" rel="noopener noreferrer"><x-icon name="book" />Open the PDF in a new tab<span class="x-vh"> (opens in a new tab)</span></a>
            @endif
        </div>
        @if (! empty($viewer))
            <p class="x-small x-muted" id="pdf-note" hidden>The search finds the pages on which all your words appear.</p>
            <p class="x-small" id="pdf-failed" role="status" hidden>The viewer could not open this file. <a href="{{ $book['url'] }}" target="_blank" rel="noopener">Open the PDF in a new tab<span class="x-vh"> (opens in a new tab)</span></a>.</p>
        @endif
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
