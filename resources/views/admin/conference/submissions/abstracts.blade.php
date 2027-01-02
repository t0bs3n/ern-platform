@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Abstract drafts from submissions | '.$conference->name.' | Admin area'])

{{-- R5-14. The confirmation page. It shows only a number and changes nothing; the button posts to the same address (no input but the
     CSRF token). The person's own submission is never counted. --}}
@section('panel')
    @include('admin.conference._nav', ['part' => 'submissions'])
    <p style="margin:0"><a class="x-link" href="{{ route('admin.conference.submissions.index', $conference) }}">All submissions of {{ $conference->name }}</a></p>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Create abstract drafts from the accepted submissions</h2>
        @if ($ownWaiting > 0)
            <p style="margin:0">{{ $ownWaiting === 1 ? 'Your own accepted submission is' : 'Your own accepted submissions are' }} not counted here. Ask another member of the conference team to create the draft.</p>
        @endif
        @if ($waiting === 0)
            <p style="margin:0">There is no accepted submission without an abstract draft.</p>
        @else
            <p style="margin:0">{{ $waiting }} accepted {{ $waiting === 1 ? 'submission has' : 'submissions have' }} no abstract draft yet.</p>
            <p style="margin:0">Each becomes a draft under Abstracts, with the title, the names and institutions of all authors, the text, the keywords and the references. The e-mail address, the reviews, the decisions and the days are not copied. Nothing is public until you publish it.</p>
            <form method="post" action="{{ route('admin.conference.submissions.abstracts.store', $conference) }}" class="x-row">
                @csrf
                <button class="btn btn-primary x-btn-sm" type="submit">Create the abstract drafts</button>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.submissions.index', $conference) }}">Cancel</a>
            </form>
        @endif
    </div>
@endsection
