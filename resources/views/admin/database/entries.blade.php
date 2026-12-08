@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Entries | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'entries'])
    <div>
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">Entries</h2>
            <a class="btn btn-primary x-btn-sm" href="{{ route('admin.database.create') }}">Add a publication</a>
        </div>
        <form method="GET" action="{{ route('admin.database.entries') }}" class="x-filters" role="search" style="margin-bottom:1rem">
            <label class="x-select" for="adm-q"><span>Find</span>
                <input id="adm-q" name="q" type="search" value="{{ $q }}" maxlength="200" placeholder="Title, author, DOI or address" autocomplete="off">
            </label>
            <label class="x-select" for="adm-status"><span>Status</span>
                <select id="adm-status" name="status">
                    <option value="">All</option>
                    <option value="published" @selected($status === 'published')>Published</option>
                    <option value="hidden" @selected($status === 'hidden')>Hidden</option>
                    <option value="merged" @selected($status === 'merged')>Merged</option>
                </select>
            </label>
            <button class="btn btn-primary x-btn-sm" type="submit">Find</button>
        </form>
        <p class="x-small x-muted">{{ $entries->total() }} {{ $entries->total() === 1 ? 'entry' : 'entries' }}</p>
        @if ($entries->isEmpty())
            <div class="x-empty">No entry matches.</div>
        @else
            <ul class="x-list">
                @foreach ($entries as $entry)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">{{ $entry->typeLabel() }} · {{ $entry->year }}@if ($entry->doi) · {{ $entry->doi }}@endif</span>
                                <span class="x-item-title" style="font-size:.9375rem">{{ $entry->title }}</span>
                                <span class="x-item-by">{{ $entry->authors }}</span>
                            </div>
                            <div class="x-row">
                                @if ($entry->status !== 'published')
                                    <span class="x-tag x-grey">{{ ucfirst($entry->status) }}</span>
                                @endif
                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.edit', $entry) }}">Edit<span class="x-vh"> {{ $entry->title }}</span></a>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($entries->hasPages())
                <nav class="news-pagination" aria-label="Entry pages">
                    @if (! $entries->onFirstPage())<a class="page-numbers" href="{{ $entries->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $entries->currentPage() }}</span>
                    @if ($entries->hasMorePages())<a class="page-numbers" href="{{ $entries->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
        @include('admin.database._search-status', ['sources' => $search])
    </div>
@endsection
