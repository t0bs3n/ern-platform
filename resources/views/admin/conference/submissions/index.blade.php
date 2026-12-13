@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Submissions | '.$conference->name.' | Admin area'])

{{-- R5-07. Read only. The columns "Final decision" and "Sent to author" say the true state today; R5-10 and R5-11 fill them.
     An own row (the signed-in person wrote it) shows the number and "Your own submission" and nothing else. --}}
@php
    $base = route('admin.conference.submissions.index', $conference);
@endphp

@section('panel')
    @include('admin.conference._nav', ['part' => 'submissions'])
    <div class="x-card x-stack" style="gap:1rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">{{ $conference->name }} submissions</h2>
            @if ($deadline)
                <span class="x-small x-muted">Abstracts are due on {{ $deadline }}</span>
            @endif
        </div>

        <p style="margin:0">{{ $total }} {{ $total === 1 ? 'submission' : 'submissions' }}@if ($drafts > 0), {{ $drafts }} {{ $drafts === 1 ? 'draft' : 'drafts' }} not submitted @endif</p>

        <form class="x-row" method="GET" action="{{ $base }}" style="align-items:flex-end">
            <x-field name="q" label="Search by title, number or author" :value="$search" maxlength="200" />
            <x-select name="status" label="Review status" :options="\App\Conference\ReviewStatus::LABELS" :value="$status" placeholder="All" />
            <button class="btn btn-outline x-btn-sm" type="submit">Show</button>
        </form>
        @if ($filtered)
            <p class="x-small x-muted" style="margin:0">{{ $submissions->count() }} of {{ $total }} {{ $total === 1 ? 'submission' : 'submissions' }}. <a class="x-link" href="{{ $base }}">Clear the filters</a></p>
        @endif

        @if ($submissions->isEmpty())
            <div class="x-empty">{{ $filtered ? 'No submission matches.' : 'No submissions yet.' }}</div>
        @else
            <div class="x-table">
                <table class="x-plaintable" style="min-width:60rem">
                    <thead><tr><th>Number</th><th>Title and corresponding author</th><th>Strand and format</th><th>Reviewers</th><th>Review status</th><th>Final decision</th><th>Sent to author</th><th><span class="x-vh">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($submissions as $submission)
                            @if ($own[$submission->id])
                                <tr>
                                    <td>{{ $submission->reference }}</td>
                                    <td colspan="7">Your own submission</td>
                                </tr>
                            @else
                                <tr>
                                    <td>{{ $submission->reference }}</td>
                                    <td><strong>{{ $submission->title }}</strong><br><span class="x-muted">{{ $submission->author_name }}</span></td>
                                    <td>{{ $submission->strand }}<br>{{ \App\Conference\SubmissionWindow::FORMATS[$submission->format] ?? '' }}</td>
                                    <td>{{ \App\Conference\ReviewStatus::reviewersOf($submission) }}</td>
                                    <td>{{ \App\Conference\ReviewStatus::LABELS[\App\Conference\ReviewStatus::forSubmission($submission)] }}</td>
                                    {{-- Filled by R5-10 (the decision) and R5-11 (the sending). --}}
                                    <td class="x-muted">Not decided</td>
                                    <td class="x-muted">Not sent</td>
                                    <td><a class="x-link" href="{{ route('admin.conference.submissions.show', [$conference, $submission]) }}">Open<span class="x-vh"> {{ $submission->reference }}</span></a></td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <p class="x-small x-muted" style="margin:0">Three separate things: the review status is internal, the final decision is saved by the editor, and "sent" shows what the author has received.</p>
    </div>
@endsection
