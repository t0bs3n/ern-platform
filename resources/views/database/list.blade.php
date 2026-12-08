@extends('layouts.site', ['nav' => 'database', 'title' => $list->name, 'description' => $list->note])

@php use App\Database\Citation; @endphp

@section('content')
    @include('database._header', ['tab' => 'lists'])
    <div class="container-ern content-wrap x-stack" style="padding-top:1.25rem">
        <div><a class="x-link" href="{{ route('database.lists') }}"><x-icon name="arrow" class="x-ic-sm x-back" /> All reading lists</a></div>
        <div class="x-card x-row x-between" style="padding:1rem 1.25rem">
            <div>
                <h2 style="font-size:1.25rem;margin:0 0 .25rem">{{ $list->name }}</h2>
                <p class="x-small x-muted" style="margin:0">{{ $list->note }} {{ $entries->count() }} {{ $entries->count() === 1 ? 'publication' : 'publications' }}.</p>
            </div>
            @if ($entries->isNotEmpty())
                <button type="button" class="btn btn-outline x-btn-sm" data-copy="list-references" data-copied="The list is copied as references." data-blocked="Copying is blocked here. Open the entries and copy them one by one." hidden>Copy the list as references</button>
            @endif
        </div>

        @if ($entries->isNotEmpty())
            @include('database._browser_note')
            <ul class="x-list">
                @foreach ($entries as $publication)
                    @include('database._row', ['publication' => $publication, 'words' => [], 'member' => $member, 'newSince' => $newSince])
                @endforeach
            </ul>
            <details class="x-details x-card" style="padding:1rem 1.25rem">
                <summary>The list as references</summary>
                <pre class="x-cite x-pre" id="list-references" style="margin-top:.75rem">{{ $entries->map(fn ($p) => Citation::apa($p))->implode("\n") }}</pre>
            </details>
        @else
            <div class="x-empty">This list has no publications yet.</div>
        @endif
    </div>
@endsection
