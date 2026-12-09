@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Cancel the assembly | Admin area'])

@section('panel')
    <form class="x-card x-stack" style="gap:1rem;max-width:40rem" method="POST" action="{{ route('admin.assembly.cancel.store', $assembly) }}">
        @csrf
        <h2 class="x-card-h" style="margin:0">Cancel {{ $assembly->title }}?</h2>
        <p style="margin:0">Members no longer see it. This cannot be undone.</p>
        @if ($stillGoingOut)
            <p style="margin:0" role="alert">The invitation is still going out. Canceling stops it at once.</p>
        @endif
        <div class="x-row">
            <button class="btn btn-primary" type="submit">Cancel the assembly</button>
            <a class="btn btn-outline" href="{{ route('admin.assembly.edit', $assembly) }}">Back</a>
        </div>
    </form>
@endsection
