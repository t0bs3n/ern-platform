@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Delete a row | People | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'people'])
    <div class="x-card">
        <h2 class="x-card-h">Delete the row of this person?</h2>
        <p><strong>{{ $person->name }}</strong></p>
        <p>Do this only when the person asks for it. This row is the only thing that keeps them out. When it is gone, the next import can bring them back into the atlas, and nobody is asked first. Works and citations do not change. The row stays in the nightly backups for up to 30 days. If an older backup is put back, the row comes back too, still taken out: then delete it again. Keep the person's request until those 30 days are over.</p>
        <form method="POST" action="{{ route('admin.database.people.destroy', $person->id) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="seen" value="{{ $seen }}">
            <div class="x-row">
                <button class="btn btn-primary" type="submit">Delete the row</button>
                <a class="btn btn-outline" href="{{ route('admin.database.people.show', $person->id) }}">Cancel</a>
            </div>
        </form>
    </div>
@endsection
