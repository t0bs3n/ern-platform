{{-- Title area and tabs of an upcoming conference (R1-06, R4-02, R4-13). $active: call, submit, program, registration or sponsors. --}}
    <section class="hero-section x-short x-hero-conf">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('conferences.index') }}">Conferences</a></li><li aria-current="page">{{ $conference->name }}</li></ol></nav>
                @php [$titlePart, $leadPart] = array_pad(explode(': ', $conference->theme, 2), 2, null); @endphp
                <h1>{{ $conference->name }}: {{ $titlePart }}</h1>
                @if ($leadPart)
                    <p>{{ $leadPart }}</p>
                @endif
                @include('conferences._info', ['withMode' => false, 'withNote' => true])
            </div>
        </div>
    </section>
    <div class="container-ern x-tabwrap">
        <nav class="x-tabs x-many" aria-label="{{ $conference->name }}">
            <a class="x-tab" href="{{ route('conferences.show', [$conference, 'call']) }}" @if ($active === 'call') aria-current="page" @endif>Call for Abstracts</a>
            <a class="x-tab" href="{{ route('conferences.submit', $conference) }}" @if ($active === 'submit') aria-current="page" @endif>Submit</a>
            <a class="x-tab" href="{{ route('conferences.show', [$conference, 'program']) }}" @if ($active === 'program') aria-current="page" @endif>Program</a>
            @if ($conference->hasRegistration())
                <a class="x-tab" href="{{ route('conferences.show', [$conference, 'registration']) }}" @if ($active === 'registration') aria-current="page" @endif>Registration</a>
            @endif
            @if ($conference->shownSponsors()->isNotEmpty())
                <a class="x-tab" href="{{ route('conferences.show', [$conference, 'sponsors']) }}" @if ($active === 'sponsors') aria-current="page" @endif>Sponsors</a>
            @endif
        </nav>
    </div>
