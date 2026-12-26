@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Send all saved decisions | '.$conference->name.' | Admin area'])

{{-- R5-11. The confirmation page of "Send all saved decisions". It shows only numbers and changes nothing; the button posts to the same
     address (no input but the CSRF token). The person's own submission and, for the final editor, conflicts are never counted. --}}
@section('panel')
    @include('admin.conference._nav', ['part' => 'submissions'])
    <p style="margin:0"><a class="x-link" href="{{ route('admin.conference.submissions.index', $conference) }}">All submissions of {{ $conference->name }}</a></p>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Send all saved decisions</h2>
        @if ($unclear > 0)
            <p style="margin:0">{{ $unclear }} not counted here, because the author may have the e-mail already. The card on the page before names {{ $unclear === 1 ? 'it' : 'them' }}.</p>
        @endif
        @if (! $enabled)
            <p style="margin:0">Sending is switched off: the mail settings are not complete.</p>
        @elseif ($saved === 0)
            <p style="margin:0">There is no saved decision waiting to be sent.</p>
        @else
            <p style="margin:0">{{ $saved }} saved and not sent.</p>
            <p style="margin:0">Each corresponding author gets an e-mail with the decision and a new private link. The e-mails go out in small batches over the next minutes. A sent decision cannot be changed.</p>
            @if ($datePassed > 0)
                <p style="margin:0">{{ $datePassed }} of them cannot be sent until the date for revised abstracts is today or later.</p>
            @endif
            <form method="post" action="{{ route('admin.conference.submissions.send-all.store', $conference) }}" class="x-row">
                @csrf
                <button class="btn btn-primary x-btn-sm" type="submit">Send all saved decisions</button>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.submissions.index', $conference) }}">Cancel</a>
            </form>
        @endif
    </div>
@endsection
