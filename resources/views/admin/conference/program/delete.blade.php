@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Remove '.$session->title.' | Admin area'])

@section('panel')
    <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
        <h2 class="x-card-h" style="margin:0">Remove a session</h2>
        @if ($talks > 0)
            <p style="margin:0">Remove this session and its {{ $talks }} {{ $talks === 1 ? 'talk' : 'talks' }} from the program? The abstracts stay.</p>
        @else
            <p style="margin:0">Remove {{ $session->title }} from the program?</p>
        @endif
        <form class="x-row" method="POST" action="{{ route('admin.conference.program.sessions.destroy', [$conference, $session]) }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-primary x-btn-sm" type="submit">Remove the session</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.program.index', $conference) }}">Cancel</a>
        </form>
    </div>
@endsection
