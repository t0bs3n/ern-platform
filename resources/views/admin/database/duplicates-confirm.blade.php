@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Merge | Duplicates | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'duplicates'])
    <div class="x-card">
        <h2 class="x-card-h">Keep this entry and merge the other into it?</h2>
        <dl class="x-facts x-small">
            <div><dt>Entry to keep</dt><dd>{{ $kept->title }} ({{ $kept->authors }}, {{ $kept->year }}{{ $kept->venue !== '' ? ', '.$kept->venue : '' }}), /database/{{ $kept->slug }}</dd></div>
            <div><dt>Entry to merge into it</dt><dd>{{ $duplicate->title }} ({{ $duplicate->authors }}, {{ $duplicate->year }}{{ $duplicate->venue !== '' ? ', '.$duplicate->venue : '' }}), /database/{{ $duplicate->slug }}</dd></div>
        </dl>
        <h3 class="x-h3">What moves to the kept entry</h3>
        <ul class="x-small">
            <li>Saved in {{ $preview['saved'] }} {{ $preview['saved'] === 1 ? "member's library" : "members' libraries" }}@if ($preview['savedBoth'] > 0) ({{ $preview['savedBoth'] }} of them saved both, they keep one)@endif</li>
            <li>{{ $preview['lists'] }} reading {{ $preview['lists'] === 1 ? 'list' : 'lists' }}</li>
            <li>{{ $preview['reports'] }} problem {{ $preview['reports'] === 1 ? 'report' : 'reports' }}</li>
            <li>{{ $preview['units'] }} teaching {{ $preview['units'] === 1 ? 'unit' : 'units' }} (published readings or drafts)</li>
            <li>{{ $preview['found'] }} found {{ $preview['found'] === 1 ? 'article' : 'articles' }} marked as already in the database</li>
        </ul>
        <p class="x-small">@if ($preview['filled'] === [])Nothing is filled in.@else Filled in from the other entry: {{ implode(', ', $preview['filled']) }}@endif</p>
        <p class="x-small">The other entry's address leads to the kept entry from now on. Nothing is deleted. A merge cannot be undone.</p>
        <form method="POST" action="{{ route('admin.database.duplicates.merge', [$duplicate->id, $kept->id]) }}">
            @csrf
            <div class="x-row">
                <button class="btn btn-primary" type="submit">Merge the entries</button>
                <a class="btn btn-outline" href="{{ route('admin.database.duplicates.compare', [$duplicate->id, $kept->id]) }}">Back to the comparison</a>
            </div>
        </form>
    </div>
@endsection
