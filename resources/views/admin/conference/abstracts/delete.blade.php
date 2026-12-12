@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Delete abstract | '.$conference->name.' | Admin area'])

@section('panel')
    @include('admin.conference._nav', ['part' => 'abstracts'])
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.conference.abstracts.destroy', [$conference, $abstract]) }}">
        @csrf
        @method('DELETE')
        <h2 class="x-card-h" style="margin:0">Delete this abstract?</h2>
        <p style="margin:0"><strong>{{ $abstract->title }}</strong></p>
        <p style="margin:0">Its page, its place in the program and its recording link are removed. Members who had it in their agenda lose it. Author claims and their links go with it. This cannot be undone.</p>
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Delete this abstract</button>
            <a class="btn btn-outline" href="{{ route('admin.conference.abstracts.edit', [$conference, $abstract]) }}">Cancel</a>
        </div>
    </form>
@endsection
