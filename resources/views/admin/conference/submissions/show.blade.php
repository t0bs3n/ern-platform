@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => $submission->reference.' | '.$conference->name.' | Admin area'])

{{-- R5-07. Read only. The page title holds the number, never the title. The e-mail address is not on this page.
     Sections 1 and 2 say the true state today; R5-08 fills the reviews, R5-10 the decision, R5-11 the history. --}}
@php
    $paragraphs = fn (string $text) => array_map(fn (string $paragraph) => preg_split('/\R/u', $paragraph), preg_split('/\R\s*\R/u', trim($text)));
@endphp

@section('panel')
    @include('admin.conference._nav', ['part' => 'submissions'])
    <p style="margin:0"><a class="x-link" href="{{ route('admin.conference.submissions.index', $conference) }}">All submissions of {{ $conference->name }}</a></p>

    <div class="x-card x-stack" style="gap:1rem">
        <div>
            <span class="x-item-meta">{{ $submission->reference }} · {{ $submission->strand }} · {{ \App\Conference\SubmissionWindow::FORMATS[$submission->format] ?? '' }}</span>
            <h2 class="x-card-h" style="margin:.25rem 0">{{ $submission->title }}</h2>
            <p class="x-muted" style="margin:0">{{ $submission->author_name }}</p>
            @if ($submittedOn)
                <p class="x-small x-muted" style="margin:0">Submitted on {{ $submittedOn }} ({{ $conference->time_label }})</p>
            @endif
            @if ($revisedOn)
                <p class="x-small x-muted" style="margin:0">Revised on {{ $revisedOn }} ({{ $conference->time_label }})</p>
            @endif
        </div>

        <div class="x-two">
            <div>
                <h3 class="x-h4" style="margin-top:0">1. Reviews</h3>
                <p>No reviewer yet.</p>
                <p class="x-small x-muted">Each reviewer writes comments and a recommendation. The final editor, one person for all submissions, decides.</p>
            </div>
            <div>
                <h3 class="x-h4" style="margin-top:0">2. Final decision by the editor</h3>
                <p>Not decided.</p>
            </div>
        </div>

        <div>
            <h3 class="x-h4" style="margin-top:0">The abstract</h3>
            @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 3])
        </div>

        <div>
            <h3 class="x-h4" style="margin-top:0">Days on which the authors cannot present</h3>
            @if ($days === [])
                <p>None given.</p>
            @else
                <ul>
                    @foreach ($days as $day)
                        <li>{{ $day }}</li>
                    @endforeach
                </ul>
            @endif
        </div>

        @if ($firstVersion !== null)
            <details class="x-details">
                <summary>Show the first version</summary>
                <h4 class="x-h4">{{ $firstVersion['title'] }}</h4>
                @foreach ($firstVersion['sections'] as $section)
                    <h5 class="x-h4">{{ $section['heading'] }}</h5>
                    @foreach ($paragraphs($section['text']) as $lines)
                        <p>@foreach ($lines as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
                    @endforeach
                @endforeach
                @if (filled($firstVersion['reference_list']))
                    <h5 class="x-h4">References</h5>
                    @foreach (preg_split('/\R/u', trim($firstVersion['reference_list'])) as $line)
                        @if (trim($line) !== '')
                            <p class="x-small">{{ $line }}</p>
                        @endif
                    @endforeach
                @endif
                @if (filled($firstVersion['keywords']))
                    <p class="x-small"><strong>Keywords:</strong> {{ $firstVersion['keywords'] }}</p>
                @endif
            </details>
        @endif
    </div>
@endsection
