{{-- An abstract as the reviewers see it (R5-03). Takes a plain array from SubmissionForm::shown() or shownOf(), so that the
     preview, the closed notice and the pages of the conference team (R5-07) and the reviewers (R5-09) show the same thing.
     $level is the heading level of the title (default 3); the six headings are one level lower. Every value goes through {{ }}. --}}
@php
    $level = (int) ($level ?? 3);
    $paragraphs = fn (string $text) => array_map(fn (string $paragraph) => preg_split('/\R/u', $paragraph), preg_split('/\R\s*\R/u', trim($text)));
@endphp
<span class="x-item-meta">{{ $abstract['format'] }} · {{ $abstract['strand'] }}</span>
<h{{ $level }} style="font-size:1.375rem;margin:.25rem 0">{{ $abstract['title'] }}</h{{ $level }}>
<p class="x-muted">{{ $abstract['byline'] }}</p>
@foreach ($abstract['sections'] as $section)
    <h{{ $level + 1 }} class="x-h4">{{ $section['heading'] }}</h{{ $level + 1 }}>
    @foreach ($paragraphs($section['text']) as $lines)
        <p>@foreach ($lines as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
    @endforeach
@endforeach
@if ($abstract['references'] !== [])
    <h{{ $level + 1 }} class="x-h4">References</h{{ $level + 1 }}>
    @foreach ($abstract['references'] as $reference)
        <p class="x-small">{{ $reference }}</p>
    @endforeach
@endif
<p class="x-small"><strong>Keywords:</strong> {{ $abstract['keywords'] }}</p>
<p class="x-small x-muted">{{ $abstract['words'] }}@if ($abstract['limit'] !== null) of {{ $abstract['limit'] }}@endif words</p>
