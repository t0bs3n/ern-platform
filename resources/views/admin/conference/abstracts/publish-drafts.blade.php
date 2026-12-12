@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Publish all drafts | '.$conference->name.' | Admin area'])

@section('panel')
    @include('admin.conference._nav', ['part' => 'abstracts'])
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.conference.abstracts.publish-drafts.store', $conference) }}">
        @csrf
        <h2 class="x-card-h" style="margin:0">@if ($drafts === 0)Publish all drafts of {{ $conference->name }}@else Publish all {{ $drafts }} {{ $drafts === 1 ? 'draft' : 'drafts' }} of {{ $conference->name }}?@endif</h2>
        @if ($drafts === 0)
            <p style="margin:0">There are no drafts to publish.</p>
            <div class="x-row"><a class="btn btn-outline" href="{{ route('admin.conference.abstracts.index', $conference) }}">Back to the abstracts</a></div>
        @else
            <p style="margin:0">They show on the conference pages at once. Hidden abstracts stay hidden.</p>
            <input type="hidden" name="count" value="{{ $drafts }}">
            <div class="x-row">
                <button class="btn btn-primary" type="submit">Publish {{ $drafts }} {{ $drafts === 1 ? 'draft' : 'drafts' }}</button>
                <a class="btn btn-outline" href="{{ route('admin.conference.abstracts.index', $conference) }}">Cancel</a>
            </div>
        @endif
    </form>
@endsection
