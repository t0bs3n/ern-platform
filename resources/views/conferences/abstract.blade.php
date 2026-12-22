@extends('layouts.site', ['formerr' => 'sent', 'nav' => 'conferences', 'title' => $abstract->title, 'description' => 'Abstract from the '.$conference->name.' Book of Abstracts: '.$abstract->byline])

@push('head')
    <link rel="canonical" href="{{ route('conferences.abstract', [$conference->slug, $abstract->id]) }}">
@endpush

@section('content')
    @php
        $listUrl = $hasList ? route('conferences.show', [$conference, 'abstracts']) : route('conferences.show', $conference);
        $line = array_values(array_filter([$sessionLine, (string) $sessionLine !== $abstract->formatLabel() ? $abstract->formatLabel() : null]));
        $line[] = 'Conference abstract, as printed in the '.$conference->name.' Book of Abstracts';
        // Each part is escaped here; the session line is already HTML with its <time> elements (R4-13).
        $lineHtml = new \Illuminate\Support\HtmlString(collect($line)->map(fn ($part) => e($part))->implode(' · '));
        $address = fn ($a) => route('conferences.abstract', [$conference->slug, $a->id]);
    @endphp
    @use('App\Conference\AbstractReading')
    <div class="container-ern content-wrap x-abstract" data-conference-zone="{{ $conference->timezone }}">
        <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('conferences.index') }}">Conferences</a></li><li><a href="{{ route('conferences.show', $conference) }}">{{ $conference->name }}</a></li><li aria-current="page">Abstract</li></ol></nav>
        <div class="x-cols">
            <article>
                <p class="x-small x-muted" style="margin-bottom:.5rem">{{ $lineHtml }}</p>
                <h1>{{ $abstract->title }}</h1>
                <p class="x-muted x-lead">{{ $abstract->byline }}</p>
                @if (! empty($abstract->authors))
                    <p class="x-small" style="margin:-.25rem 0 1.25rem"><span class="x-muted">More by </span>@foreach ($abstract->authors as $name)<a class="x-link" href="{{ url('database') }}?author={{ rawurlencode(AbstractReading::surname((string) $name)) }}">{{ $name }}</a>@if (! $loop->last), @endif @endforeach</p>
                @endif
                {{-- The link to the researcher pages of confirmed authors (R4-35): worked out in the controller, only for signed-in members. --}}
                @if ($authorLinks !== [])
                    <p class="x-small" style="margin:-.75rem 0 1.25rem"><span class="x-muted">Researcher page: </span>@foreach ($authorLinks as $position => $researcherPage)<a class="x-link" href="{{ $researcherPage }}">{{ $abstract->authors[$position] }}</a>@if (! $loop->last), @endif @endforeach</p>
                @endif
                {{-- The video area (R4-10). The state comes from the model only: a shown recording, "in preparation", or nothing (no card before the conference). --}}
                @if ($recording)
                    @include('teaching.partials.watch', ['chapters' => [], 'playerTitle' => $abstract->title])
                @elseif ($abstract->showsRecordingSoon())
                    @include('teaching.partials.watch', ['recording' => null, 'chapters' => [], 'preparationText' => 'The recording of this talk is in preparation', 'preparationNote' => 'It appears here as soon as it is on the ERN YouTube channel.'])
                @elseif ($conference->status !== \App\Models\Conference::UPCOMING)
                    <div class="x-card x-norec"><x-icon name="video" /><div><strong>No recording is available for this talk</strong><p class="x-small x-muted" style="margin:.125rem 0 0">The abstract, its references and related talks are on this page.</p></div></div>
                @endif
                {{-- The teaching unit (R4-21): only when the unit is public and neither title is withheld. --}}
                @if ($teachingUnit !== null)
                    <div class="x-card" style="margin-bottom:1.5rem">
                        <h2 style="font-size:1.0625rem;margin:0 0 .25rem">Teaching unit</h2>
                        <p style="margin:0 0 .75rem">{{ $teachingUnit->title }}</p>
                        <a class="btn btn-outline x-btn-sm" href="{{ route('teaching.show', $teachingUnit->slug) }}">Open the teaching unit</a>
                    </div>
                @endif
                <div class="x-abstract-body">
                    @foreach ($abstract->sections ?? [] as $section)
                        @if (filled($section['heading'] ?? ''))<h2>{{ $section['heading'] }}</h2>@endif
                        @foreach (preg_split('/\n{2,}/', (string) ($section['text'] ?? '')) as $paragraph)
                            @if (trim($paragraph) !== '')<p>{{ trim($paragraph) }}</p>@endif
                        @endforeach
                    @endforeach
                </div>
                @if ($recording && $passages !== [])
                    @include('teaching.partials.transcript', ['transcriptAction' => route('conferences.abstract', [$conference->slug, $abstract->id]).'#transcript', 'transcriptParam' => 'tq', 'transcriptSectionId' => 'transcript', 'transcriptLevel' => 2, 'transcriptChecked' => (bool) $abstract->transcript_checked])
                @endif
                @if (! empty($abstract->keywords))
                    <h2 style="font-size:1.0625rem;margin:1.75rem 0 .25rem">Keywords</h2>
                    @if ($hasList)
                        <p class="x-small x-muted" style="margin-bottom:.625rem">A keyword shows all {{ $conference->name }} abstracts that carry it.</p>
                    @endif
                    <div class="x-chips">
                        @foreach ($abstract->keywords as $keyword)
                            @if ($hasList)
                                <a class="x-chip" href="{{ route('conferences.show', ['conference' => $conference, 'tab' => 'abstracts', 'keyword' => $keyword]) }}">{{ $keyword }}</a>
                            @else
                                <span class="x-chip">{{ $keyword }}</span>
                            @endif
                        @endforeach
                    </div>
                @endif
                @if ($references !== [])
                    <h2 style="font-size:1.0625rem;margin:1.75rem 0 .625rem">References</h2>
                    <ul class="x-refs">
                        @foreach ($references as $pieces)
                            <li>@php
                                // Every piece is escaped with e(); written inline so that no space appears before a full stop.
                                foreach ($pieces as $piece) {
                                    if (isset($piece['url'])) {
                                        echo '<a class="x-link" href="'.e($piece['url']).'" rel="noopener noreferrer">'.e($piece['text']).'</a>';
                                    } else {
                                        echo e($piece['text']);
                                    }
                                    if (isset($piece['entry'])) {
                                        echo '&nbsp;<a class="x-tag" href="'.e(route('database.show', $piece['entry'])).'">In the database</a>';
                                    }
                                }
                            @endphp</li>
                        @endforeach
                    </ul>
                @endif
                <div class="x-row x-between" style="margin-top:2.5rem;padding-top:1.5rem;border-top:1px solid hsl(var(--border))">
                    @if ($previous)<a href="{{ $address($previous) }}" class="btn btn-outline x-btn-sm" rel="prev">Previous abstract</a>@else<span></span>@endif
                    @if ($next)<a href="{{ $address($next) }}" class="btn btn-outline x-btn-sm" rel="next">Next abstract</a>@endif
                </div>
            </article>
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h2 class="x-card-h">Cite this abstract</h2>
                    <p class="x-cite" id="cite-text">{{ $citation }}</p>
                    <div class="x-row" style="margin-top:.75rem"><button type="button" class="btn btn-primary x-btn-sm" data-copy="cite-text" data-copied="Citation copied" data-blocked="Copying is blocked here. Select the citation and copy it." hidden>Copy citation</button></div>
                </div>
                <div class="x-card">
                    <h2 class="x-card-h">In the book</h2>
                    <p class="x-small">{{ $conference->name }} Book of Abstracts{{ $abstract->book_page ? ', page '.$abstract->book_page : '' }}</p>
                    @if (filled($sessionLine))<p class="x-small x-muted">{{ $sessionLine }}</p>@endif
                    <a href="{{ $listUrl }}" class="x-small">{{ $hasList ? 'Back to all abstracts' : 'Back to '.$conference->name }}</a>
                </div>
                @if ($claimOffered !== [] || $ownClaim !== null)
                    @include('conferences._claim', ['claim' => $ownClaim, 'offered' => $claimOffered])
                @endif
                @if ($related->isNotEmpty())
                    <div class="x-card">
                        <h2 class="x-card-h">Related talks</h2>
                        <div style="display:grid;gap:.75rem">
                            @foreach ($related as $other)
                                <a href="{{ $address($other) }}" class="x-small" style="font-weight:500">{{ $other->title }}<span class="x-muted" style="display:block;font-weight:400">{{ $other->byline }}</span></a>
                            @endforeach
                        </div>
                    </div>
                @endif
            </aside>
        </div>
    </div>
@endsection
