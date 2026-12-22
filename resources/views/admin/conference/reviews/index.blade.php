@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'My reviews | Admin area'])

{{-- R5-09. The reviewer's own assignments, nothing else: no e-mail address, no other reviewer, no internal status. --}}
@section('panel')
    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">My reviews</h2>
        @if ($rows->isEmpty())
            <div class="x-empty">You have no reviews yet.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable" style="min-width:44rem">
                    <thead><tr><th>Number</th><th>Title</th><th>Strand and format</th><th>State</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $submission = $row->submission;
                                // R5-12: the version the reviewer reviewed, never the revised one (no hint that there was a revision).
                                $first = $submission->firstVersion();
                                $listTitle = $first['title'] ?? $submission->title;
                                $listStrand = $first !== null && $first['extended'] ? $first['strand'] : $submission->strand;
                                $listFormat = $first !== null && $first['extended'] ? $first['format'] : $submission->format;
                            @endphp
                            @if ($hidden[$row->id] !== null)
                                <tr>
                                    <td>{{ $submission->reference }}</td>
                                    <td colspan="3">{{ $hidden[$row->id] }}</td>
                                </tr>
                            @else
                                <tr>
                                    <td>{{ $submission->reference }}</td>
                                    <td><a class="x-link" href="{{ route('admin.conference.reviews.show', $row) }}"><strong>{{ $listTitle }}</strong><span class="x-vh"> ({{ $submission->reference }})</span></a></td>
                                    <td>{{ $listStrand }}<br>{{ \App\Conference\SubmissionWindow::FORMATS[(string) $listFormat] ?? '' }}</td>
                                    <td>{{ $row->status === \App\Models\SubmissionReview::OPEN ? 'Open' : (\App\Conference\ReviewerAssignment::isOpenFor($submission) ? 'Done' : 'Closed') }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
