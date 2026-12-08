@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Delete proposal | Teaching | Admin area'])

@php
    use App\Teaching\ProposalStatus;

    $outcome = ProposalStatus::outcome($proposal);
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'proposals'])
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.teaching.proposals.destroy', $proposal) }}">
        @csrf
        @method('DELETE')
        @include('admin.teaching._stamp')
        <h2 class="x-card-h" style="margin:0">Delete this proposal?</h2>
        <p style="margin:0"><strong>{{ $proposal->title }}</strong> by {{ $proposal->name }}</p>
        <p style="margin:0">Use this for spam. The proposal, its feedback and its files are deleted. This cannot be undone.</p>
        @if ($hasLinks)
            <p style="margin:0">A lecture date or a teaching unit points to this proposal. They stay, without the link.</p>
        @endif
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Delete this proposal</button>
            <a class="btn btn-outline" href="{{ route('admin.teaching.proposals.show', $proposal) }}">Cancel</a>
        </div>
    </form>
@endsection
