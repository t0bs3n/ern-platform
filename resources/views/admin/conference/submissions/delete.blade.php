@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Delete submission | '.$conference->name.' | Admin area'])

{{-- R5-13. The page title and the heading hold the number, never the title; the title is shown once, as text. --}}
@section('panel')
    @include('admin.conference._nav', ['part' => 'submissions'])
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.conference.submissions.destroy', [$conference, $submission]) }}">
        @csrf
        @method('DELETE')
        <h2 class="x-card-h" style="margin:0">Delete this submission?</h2>
        <p style="margin:0"><strong>{{ $submission->reference }}</strong> · {{ $submission->title }}</p>
        <p style="margin:0">Its text, its reviews and its decisions are removed. An abstract made from it stays. This cannot be undone.</p>
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Delete this submission</button>
            <a class="btn btn-outline" href="{{ route('admin.conference.submissions.show', [$conference, $submission]) }}">Cancel</a>
        </div>
    </form>
@endsection
