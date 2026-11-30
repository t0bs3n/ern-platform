@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Delete list | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'lists'])
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.database.lists.destroy', $list) }}">
        @csrf
        @method('DELETE')
        <h2 class="x-card-h" style="margin:0">Delete the list "{{ $list->name }}"?</h2>
        <p style="margin:0">The list goes, and its address stops working. Its publications stay in the database.</p>
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Delete the list</button>
            <a class="btn btn-outline" href="{{ route('admin.database.lists.edit', $list) }}">Keep the list</a>
        </div>
    </form>
@endsection
