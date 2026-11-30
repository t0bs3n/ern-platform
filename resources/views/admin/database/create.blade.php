@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Add a publication | Database | Admin area'])

@php $existing = session('existing') ? \App\Models\Publication::find(session('existing')) : null; @endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'entries'])
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <div class="x-row x-between">
            <h2 class="x-h2" style="margin:0">Add a publication</h2>
            <a class="x-link" href="{{ route('admin.database.entries') }}">Back to the entries</a>
        </div>
        <form class="x-card x-stack" style="gap:.75rem" method="POST" novalidate action="{{ route('admin.database.fetch') }}">
            @csrf
            <p class="x-small x-muted" style="margin:0">Enter a DOI. The details are filled in.</p>
            <x-field name="fetch_doi" label="DOI" :value="old('fetch_doi')" help="For example 10.1186/s40798-026-01134-6" />
            <div><button class="btn btn-outline x-btn-sm" type="submit">Fill in the details</button></div>
            @if ($existing)
                <p class="x-small" role="status" style="margin:0">This DOI is in the database already: <a href="{{ route('admin.database.edit', $existing) }}">{{ $existing->title }}</a></p>
            @endif
        </form>
        <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.database.store') }}">
            @csrf
            <h2 class="x-card-h" style="margin:0">{{ $fetched ? 'Check the details' : 'The details' }}</h2>
            @include('admin.database._fields', ['entry' => $entry])
            <div class="x-row"><button class="btn btn-primary" type="submit">Add to the database</button></div>
        </form>
    </div>
@endsection
