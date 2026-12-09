@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Cancel the vote | Admin area'])

@section('panel')
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.assembly.votes.cancel.store', [$assembly, $vote]) }}">
        @csrf
        <h2 class="x-card-h" style="margin:0">Cancel this vote? Every ballot cast so far is deleted and nothing is counted.</h2>
        <p style="margin:0">{{ $vote->title }}</p>
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Cancel the vote</button>
            <a class="btn btn-outline" href="{{ route('admin.assembly.votes.edit', [$assembly, $vote]) }}">Back</a>
        </div>
    </form>
@endsection
