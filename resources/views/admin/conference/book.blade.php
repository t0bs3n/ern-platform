@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Book of Abstracts of '.$conference->name.' | Admin area'])

@section('panel')
    @include('admin.conference._nav', ['part' => 'book'])
    <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Book of Abstracts: {{ $conference->name }}</h2>
            <a class="x-link" href="{{ route('admin.conference.index') }}">Back to the conferences</a>
        </div>

        @if ($fileExists)
            <p style="margin:0">{{ number_format((int) $conference->book_pdf_pages) }} {{ $conference->book_pdf_pages === 1 ? 'page' : 'pages' }}, {{ \App\Conference\BookPdf::sizeText((int) $conference->book_pdf_bytes) }}.</p>
            @if ($conference->isDraft())
                <p class="x-small x-muted" style="margin:0">You can open it here once the conference is published.</p>
            @else
                <p style="margin:0"><a class="x-link" href="{{ route('conferences.book-pdf', $conference->slug) }}" target="_blank" rel="noopener">Open the PDF<span class="x-vh"> (opens in a new tab)</span></a></p>
            @endif
        @elseif ($stored)
            <p style="margin:0" role="alert">{{ \App\Conference\BookPdf::MISSING }}</p>
        @else
            <p style="margin:0">No PDF is uploaded.</p>
            @if (filled($conference->book_pdf_url))
                <p class="x-small x-muted" style="margin:0">Until you upload one, the site links to the book on the current website.</p>
            @endif
        @endif
    </div>

    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" enctype="multipart/form-data" novalidate action="{{ route('admin.conference.book.store', $conference) }}">
        @csrf
        <x-field name="book" label="PDF file" type="file" accept="application/pdf" help="PDF only, at most 40 MB. The file is public at once. Choose it again to replace the stored file." />
        <x-field name="pages" label="Number of pages" type="number" min="1" max="2000" :value="old('pages', $conference->book_pdf_pages)" mark="required" help="Type the number of pages. The site does not read it from the file." />
        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit">{{ $fileExists ? 'Save' : 'Upload the PDF' }}</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.index') }}">Cancel</a>
        </div>
    </form>

    @if ($stored)
        <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
            <form method="POST" action="{{ route('admin.conference.book.destroy', $conference) }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-outline x-btn-sm" type="submit">Remove the file</button>
            </form>
        </div>
    @endif
@endsection
