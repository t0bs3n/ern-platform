@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Confirm this result | Admin area'])

@section('panel')
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <h2 class="x-card-h" style="margin:0">Confirm this result?</h2>
        @include('assembly._result', ['vote' => $vote, 'candidates' => $candidates])
        <form class="x-card x-stack" style="gap:1rem" method="POST" action="{{ route('admin.assembly.votes.confirm.store', [$assembly, $vote]) }}">
            @csrf
            <p style="margin:0">Confirming deletes the record of who has voted. The result cannot be changed afterwards.</p>
            <div class="x-row">
                <button class="btn btn-primary" type="submit">Confirm the result</button>
                <a class="btn btn-outline" href="{{ route('admin.assembly.votes.edit', [$assembly, $vote]) }}">Back</a>
            </div>
        </form>
    </div>
@endsection
