@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => $submission->reference.' | '.$conference->name.' | Admin area'])

{{-- R5-07. The page title holds the number, never the title. The e-mail address is only inside the contact form of R5-13 (team and admin only).
     Section 1 (R5-08) shows the reviews; section 2 (R5-10) the final decision and the preview of the e-mail; R5-11 adds the history of sent decisions. --}}
@php
    $firstDays = collect($firstVersion['unavailable_days'] ?? [])->sort()->map(fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('l j F Y'))->values()->all();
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
            @if ($firstVersion !== null)
                <p class="x-small" style="margin:.25rem 0 0">{{ $changedParts === [] ? 'Nothing was changed in the revision.' : 'Changed in the revision: '.implode(', ', $changedParts).'.' }}</p>
            @endif
        </div>

        <div class="x-two">
            <div>
                @include('admin.conference.submissions._reviews')
            </div>
            <div>
                @include('admin.conference.submissions._decision')
                @include('admin.conference.submissions._history')
            </div>
        </div>

        @isset($contactHash)
            @include('admin.conference.submissions._contact')
        @endisset
        @can('delete', $submission)
            <p style="margin:0"><a class="x-link" href="{{ route('admin.conference.submissions.delete', [$conference, $submission]) }}">Delete this submission</a></p>
        @endcan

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
                @if ($firstVersion['extended'])
                    <p class="x-item-meta">{{ \App\Conference\SubmissionWindow::FORMATS[(string) $firstVersion['format']] ?? '' }} · {{ $firstVersion['strand'] }}</p>
                    <p class="x-muted">{{ $submission->author_name }}, {{ $firstVersion['affiliation'] }}@foreach (\App\Conference\SubmissionForm::lines((string) $firstVersion['coauthors']) as $line); {{ $line }}@endforeach</p>
                @endif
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
                @if ($firstVersion['extended'])
                    <p class="x-small"><strong>Days on which the authors could not present:</strong> {{ $firstDays === [] ? 'None given.' : implode(', ', $firstDays) }}</p>
                @endif
            </details>
        @endif
    </div>
@endsection
