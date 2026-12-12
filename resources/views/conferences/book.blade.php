@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name.': '.($abstractCount > 0 ? 'Book as PDF' : 'Book of Abstracts'), 'description' => 'The Book of Abstracts of '.$conference->name.' as a PDF.'])

@section('content')
    @include('conferences._past-head', ['active' => 'book'])
    {{-- The panel id and the button class stay the same when R4-32 mounts the viewer beside the button. --}}
    <div class="container-ern content-wrap x-stack" role="tabpanel" id="book">
        <h2 class="x-vh">{{ $abstractCount > 0 ? 'Book as PDF' : 'Book of Abstracts' }} of {{ $conference->name }}</h2>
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
    </div>
@endsection
