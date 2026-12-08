{{-- "Save this search" (R2-12). Only when a word or a filter is set; "New" and sorting are never saved. --}}
@php
    $save = \Illuminate\Support\Arr::except($query->toParams(), 'new');
@endphp
@if ($save !== [])
    @if ($member)
        {{-- The words go in the body of the request, so they never land in an address. --}}
        <form method="POST" action="{{ route('saved.searches.store') }}" class="x-inline">
            @csrf
            @foreach ($save as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <button type="submit" class="x-link">Save this search</button>
        </form>
    @elseif (! auth()->check())
        <a class="x-link" href="{{ route('login') }}" data-search-guest>Sign in to save this search</a>
        {{-- With scripts, the link above gives way to this button. It carries only what the page shows to everyone. --}}
        <button type="button" class="x-link" hidden data-browser-search data-key="{{ \App\Database\SavedSearches::hash($save) }}" data-label="{{ $query->label() }}" data-params="{{ json_encode($save) }}">Save this search</button>
    @endif
@endif
