@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Remove '.$sponsor->name.' | Admin area'])

@section('panel')
    <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
        <h2 class="x-card-h" style="margin:0">Remove a sponsor</h2>
        <p style="margin:0">Remove {{ $sponsor->name }}? Its logo is deleted. This cannot be undone.</p>
        <form class="x-row" method="POST" action="{{ route('admin.conference.sponsors.destroy', [$conference, $sponsor]) }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-primary x-btn-sm" type="submit">Remove the sponsor</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.sponsors.edit', [$conference, $sponsor]) }}">Cancel</a>
        </form>
    </div>
@endsection
