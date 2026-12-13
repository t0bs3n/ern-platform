{{-- Title area and tabs of a past conference (R1-06, R4-05, R4-13, R4-19). $active: abstracts, program, summary, book or sponsors. $book is the book link or null; $programTab is true when the published program has something to show.
     The tabs show only when there are two or more. --}}
    <section class="hero-section x-short x-hero-conf">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('conferences.index') }}">Conferences</a></li><li aria-current="page">{{ $conference->name }}</li></ol></nav>
                <h1>{{ $conference->name }}: {{ $conference->theme }}</h1>
                @include('conferences._info', ['withNote' => true])
            </div>
        </div>
    </section>
    @php $sponsorsTab = $conference->shownSponsors()->isNotEmpty(); @endphp
    @if ($abstractCount > 0 || ($book ?? null) !== null || ($programTab ?? false) || $sponsorsTab)
        <div class="container-ern x-tabwrap">
            <nav class="x-tabs x-many" aria-label="{{ $conference->name }}">
                @if ($abstractCount > 0)
                    <a class="x-tab" href="{{ route('conferences.show', [$conference, 'abstracts']) }}" @if ($active === 'abstracts') aria-current="page" @endif>Abstracts and talks ({{ $abstractCount }})</a>
                @endif
                @if ($programTab ?? false)
                    <a class="x-tab" href="{{ route('conferences.show', [$conference, 'program']) }}" @if ($active === 'program') aria-current="page" @endif>Program</a>
                @endif
                <a class="x-tab" href="{{ route('conferences.show', [$conference, 'summary']) }}" @if ($active === 'summary') aria-current="page" @endif>Summary</a>
                @if (($book ?? null) !== null)
                    <a class="x-tab" href="{{ route('conferences.show', [$conference, 'book']) }}" @if ($active === 'book') aria-current="page" @endif>{{ $abstractCount > 0 ? 'Book as PDF' : 'Book of Abstracts' }}</a>
                @endif
                @if ($sponsorsTab)
                    <a class="x-tab" href="{{ route('conferences.show', [$conference, 'sponsors']) }}" @if ($active === 'sponsors') aria-current="page" @endif>Sponsors</a>
                @endif
            </nav>
        </div>
    @endif
