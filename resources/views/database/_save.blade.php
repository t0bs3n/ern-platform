{{-- The save button of a publication (R2-10). $variant: "row" (lists) or "page" (publication page). --}}
@php
    $viewer = auth()->user();
    $canSave = $viewer && $viewer->can('use-member-area');
    $isSaved = $canSave && app(\App\Database\SavedLibrary::class)->has($viewer, $publication->id);
    $labels = $variant === 'page' ? ['Save to my library', 'Saved in my library'] : ['Save', 'Saved'];
@endphp
@if ($canSave)
    <form method="POST" action="{{ route($isSaved ? 'saved.destroy' : 'saved.store', $publication->slug) }}" class="x-inline">
        @csrf
        @if ($isSaved) @method('DELETE') @endif
        <input type="hidden" name="at" value="{{ $variant }}">
        <button type="submit" class="btn {{ $variant === 'page' && ! $isSaved ? 'btn-primary' : 'btn-outline' }} x-btn-sm{{ $isSaved ? ' x-saved' : '' }}"><x-icon name="save" />{{ $isSaved ? $labels[1] : $labels[0] }}<span class="x-vh">{{ $isSaved ? ': remove from my library' : '' }}{{ $variant === 'row' ? ' '.$publication->title : '' }}</span></button>
    </form>
    {{-- The answer to "Save" or "Remove" stands next to the button the page scrolls back to. --}}
    @if (session('saved_slug') === $publication->slug && session('status'))
        <p class="x-small" role="status" style="margin:.25rem 0 0;flex-basis:100%">{{ session('status') }}</p>
    @endif
@elseif (! $viewer)
    <a class="btn btn-outline x-btn-sm" href="{{ route('login') }}" data-save-guest><x-icon name="save" />Sign in to save</a>
    {{-- R2-11: with scripts, the link above gives way to this button. It carries only what the page shows to everyone. --}}
    <span hidden data-browser-save data-slug="{{ $publication->slug }}" data-title="{{ $publication->title }}" data-authors="{{ $publication->authors }}" data-meta="{{ $publication->typeLabel() }} · {{ $publication->year }}" data-reference="{{ \App\Database\Citation::apa($publication) }}" data-variant="{{ $variant }}" data-off="{{ $labels[0] }}" data-on="{{ $labels[1] }}">
        <button type="button" class="btn {{ $variant === 'page' ? 'btn-primary' : 'btn-outline' }} x-btn-sm" aria-pressed="false" aria-describedby="browser-note"><x-icon name="save" /><span data-browser-label>{{ $labels[0] }}</span><span class="x-vh" data-browser-vh>{{ $variant === 'row' ? ' '.$publication->title : '' }}</span></button>
    </span>
@endif
