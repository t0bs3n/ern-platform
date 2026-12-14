@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Conference | Admin area'])

@section('panel')
    @can('manage-conference')
        <div class="x-card">
            <div class="x-row x-between" style="margin-bottom:1rem">
                <h2 class="x-card-h" style="margin:0">Conferences</h2>
                <a class="btn btn-primary x-btn-sm" href="{{ route('admin.conference.create') }}">Add a conference</a>
            </div>
            <ul class="x-admlist">
                @foreach ($conferences as $conference)
                    <li>
                        <span>{{ $conference->name }}: {{ $conference->theme }}
                            <small class="x-muted">{{ $conference->datesText() }}@unless ($conference->isDraft()) · {{ $conference->status === \App\Models\Conference::UPCOMING ? 'Upcoming' : 'Past' }}@endunless</small>
                            @if ($conference->isDraft())
                                <span class="x-tag x-grey">Draft, not public</span>
                            @endif
                            <small class="x-muted">{{ $conference->abstracts_count }} {{ $conference->abstracts_count === 1 ? 'abstract' : 'abstracts' }}, {{ $conference->drafts_count }} {{ $conference->drafts_count === 1 ? 'draft' : 'drafts' }}{{ ($waiting = (int) ($openClaims[$conference->id] ?? 0)) > 0 ? ', '.$waiting.' author '.($waiting === 1 ? 'claim' : 'claims').' waiting' : '' }}</small>
                        </span>
                        <span class="x-row">
                            <a class="x-link" href="{{ route('admin.conference.abstracts.index', $conference) }}">Abstracts<span class="x-vh"> of {{ $conference->name }}</span></a>
                            <a class="x-link" href="{{ route('admin.conference.program.index', $conference) }}">Program<span class="x-vh"> of {{ $conference->name }}</span></a>
                            <a class="x-link" href="{{ route('admin.conference.book.edit', $conference) }}">Book<span class="x-vh"> of Abstracts of {{ $conference->name }}</span></a>
                            <a class="x-link" href="{{ route('admin.conference.claims.index', $conference) }}">Author claims<span class="x-vh"> of {{ $conference->name }}</span></a>
                            @if ($conference->submissions_on_platform || $conference->submitted_count > 0)
                                <a class="x-link" href="{{ route('admin.conference.submissions.index', $conference) }}">Submissions ({{ $conference->submitted_count }})<span class="x-vh"> of {{ $conference->name }}</span></a>
                            @endif
                            <a class="x-link" href="{{ route('admin.conference.sponsors.index', $conference) }}">Sponsors<span class="x-vh"> of {{ $conference->name }}</span></a>
                            <a class="x-link" href="{{ route('admin.conference.edit', $conference) }}">Edit<span class="x-vh"> {{ $conference->name }}</span></a>
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
        <div class="x-card">
            <h2 class="x-card-h">Program</h2>
            <p class="x-muted">Place the accepted abstracts into sessions and halls. The result is the program page.</p>
            @if ($conferences->isNotEmpty())
                {{-- The newest conference by its first day, a draft included. --}}
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.program.index', $conferences->first()) }}">Build the program</a>
            @endif
        </div>
        <div class="x-card">
            <h2 class="x-card-h">Book of Abstracts</h2>
            <p class="x-muted">Upload the PDF and publish the abstracts as pages.</p>
            @if ($conferences->isNotEmpty())
                {{-- The newest conference by its first day, a draft included (the same rule as the Sponsors card). --}}
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.book.edit', $conferences->first()) }}">Upload the PDF</a>
            @endif
        </div>
        <div class="x-card">
            <h2 class="x-card-h">Sponsors</h2>
            <p class="x-muted">Add a logo, choose the level and set the link of the sponsor.</p>
            @if ($conferences->isNotEmpty())
                {{-- The newest conference by its first day, a draft included. --}}
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.sponsors.index', $conferences->first()) }}">Manage sponsors</a>
            @endif
        </div>
    @elsecan('see-submissions')
        {{-- The final editor without the conference team role (R5-07): only the submissions. --}}
        <div class="x-card">
            <h2 class="x-card-h">Submissions</h2>
            @if ($submissionConferences->isEmpty())
                <p class="x-muted">No conference takes submissions on this site yet.</p>
            @else
                <ul class="x-admlist">
                    @foreach ($submissionConferences as $conference)
                        <li>
                            <span>{{ $conference->name }}: {{ $conference->theme }}</span>
                            <a class="x-link" href="{{ route('admin.conference.submissions.index', $conference) }}">Submissions ({{ $conference->submitted_count }})<span class="x-vh"> of {{ $conference->name }}</span></a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @elseif (! $reviewer)
        <div>
            <h2 class="x-h2">Conference</h2>
            <p class="x-muted">The submissions for review will appear here.</p>
        </div>
    @endcan
    @if ($reviewer)
        {{-- Everyone who holds the role Reviewer, whatever other roles they have (R5-09, decided by Tobi). --}}
        <div class="x-card">
            <h2 class="x-card-h">My reviews</h2>
            <p class="x-muted">The abstracts that the conference team asked you to review.</p>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.reviews.index') }}">My reviews</a>
        </div>
    @endif
@endsection
