@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Edit entry | Database | Admin area'])

@php use App\Models\Publication; @endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'entries'])
    <div class="x-cols">
        <div class="x-stack" style="gap:1rem">
            @if ($publication->status === Publication::MERGED)
                <div class="x-card"><p style="margin:0">This entry was merged into
                    @if ($publication->mergedInto)<a href="{{ route('admin.database.edit', $publication->mergedInto) }}">{{ $publication->mergedInto->title }}</a>@else another entry @endif.
                    It cannot be edited.</p></div>
            @else
                <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.database.update', $publication) }}">
                    @csrf
                    @method('PUT')
                    <div class="x-row x-between">
                        <h2 class="x-card-h" style="margin:0">Edit entry</h2>
                        <a class="x-link" href="{{ route('admin.database.entries') }}">Back to the entries</a>
                    </div>
                    <x-select name="type" label="Type" :options="Publication::TYPES" :value="old('type', $publication->type)" mark="required" />
                    <x-textarea name="title" label="Title" :value="old('title', $publication->title)" rows="2" mark="required" />
                    <x-textarea name="authors" label="Authors" :value="old('authors', $publication->authors)" rows="2" help="As in the citation: Surname, A., & Surname, B." mark="required" />
                    <div class="x-two">
                        <x-field name="year" label="Year" type="number" :value="old('year', $publication->year)" mark="required" />
                        <x-select name="language" label="Language" :options="Publication::LANGUAGES" :value="old('language', $publication->language)" mark="required" />
                    </div>
                    <x-field name="venue" label="Journal, publisher or book" :value="old('venue', $publication->venue)" help="With volume and issue, as in the citation: Journal Name, 12(1)" mark="required" />
                    <x-field name="doi" label="DOI" :value="old('doi', $publication->doi)" help="For example 10.1186/s40798-026-01134-6" />
                    <x-field name="url" label="Address" :value="old('url', $publication->url)" help="Only when there is no DOI. https:// only." />
                    <x-select name="topic" label="Topic" :options="Publication::TOPICS" :value="old('topic', $publication->topic)" placeholder="Not sorted yet" />
                    <label class="x-check" for="f-open_access"><input type="checkbox" id="f-open_access" name="open_access" value="1" @checked(old('open_access', $publication->open_access))><span>Open access</span></label>
                    <x-textarea name="summary" label="Summary" :value="old('summary', $publication->summary)" rows="4" help="Written by the ERN database team, at most 1,500 characters. Plain text." />
                    <div class="x-row"><button class="btn btn-primary" type="submit">Save</button></div>
                </form>
            @endif
        </div>
        <aside class="x-stack" style="gap:1rem">
            <div class="x-card">
                <h2 class="x-card-h">Status</h2>
                <p class="x-small">{{ ucfirst($publication->status) }}. @if ($publication->status === Publication::PUBLISHED)<a href="{{ route('database.show', $publication->slug) }}">Open its public page</a>@endif</p>
                @if ($publication->status === Publication::PUBLISHED)
                    <form method="POST" action="{{ route('admin.database.hide', $publication) }}">
                        @csrf
                        <button class="btn btn-outline x-btn-sm" type="submit">Hide from the database</button>
                    </form>
                @elseif ($publication->status === Publication::HIDDEN)
                    <form method="POST" action="{{ route('admin.database.show', $publication) }}">
                        @csrf
                        <button class="btn btn-outline x-btn-sm" type="submit">Show again</button>
                    </form>
                @endif
                <p class="x-small x-muted" style="margin:.75rem 0 0">Address: /database/{{ $publication->slug }}. Last checked: {{ $publication->checked_at?->format('j F Y') ?? 'never' }}.</p>
            </div>
        </aside>
    </div>
@endsection
