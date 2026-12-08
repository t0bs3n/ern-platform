@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Delete teaching unit | Teaching | Admin area'])

@section('panel')
    @include('admin.teaching._nav', ['part' => 'library'])
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.teaching.units.destroy', $unit) }}">
        @csrf
        @method('DELETE')
        <h2 class="x-card-h" style="margin:0">Delete this teaching unit?</h2>
        <p style="margin:0"><strong>{{ $unit->title }}</strong></p>
        <p style="margin:0">Its page, its package and its slides are deleted. Lectures of the series that point to it lose the link. This cannot be undone.</p>
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Delete this teaching unit</button>
            <a class="btn btn-outline" href="{{ route('admin.teaching.units.edit', $unit) }}">Cancel</a>
        </div>
    </form>
@endsection
