{{-- One talk or item of the program (R4-13). Only a public abstract is linked; an item shows its title and speaker line.
     A member gets the agenda button (a small form, R4-14) at the end of the row, except in a break. $agenda is null for everyone else.
     A guest gets (R4-15) a link to sign-in and, hidden until the script runs, a button that keeps the talk in the browser. $guestAgenda is null for everyone else. --}}
@php
    $showAgenda = $agenda !== null && ! ($inBreak ?? false);
    $on = $showAgenda && isset($agenda['ids'][$slot->id]);
    $title = $slot->label();
    $showGuest = ($guestAgenda ?? null) !== null && ! ($inBreak ?? false);
@endphp
<li id="slot-{{ $slot->id }}">
    {{ \App\Conference\ProgramPage::time($slot->starts_at, $conference) }}
    <div>
        @if ($slot->isTalk())
            <a href="{{ route('conferences.abstract', [$conference->slug, $slot->conference_abstract_id]) }}">{{ $slot->conferenceAbstract->title }}</a>
            <span class="x-small x-muted">{{ $slot->conferenceAbstract->byline }}@if ($slot->conferenceAbstract->format === 'panel') · Panel @endif</span>
        @else
            <span style="font-weight:500;display:block">{{ $slot->title }}</span>
            @if (filled($slot->speaker_line))<span class="x-small x-muted">{{ $slot->speaker_line }}</span>@endif
        @endif
        @if ($showAgenda && session('agenda_slot') === $slot->id && session('agenda_status'))
            <p class="x-small" role="status" style="margin:.25rem 0 0">{{ session('agenda_status') }}</p>
        @endif
    </div>
    @if ($showAgenda)
        <form method="POST" action="{{ route($on ? 'conferences.agenda.destroy' : 'conferences.agenda.store', [$conference->slug, $slot->id]) }}" class="x-inline" data-agenda-form data-title="{{ $title }}" data-add="{{ route('conferences.agenda.store', [$conference->slug, $slot->id]) }}" data-remove="{{ route('conferences.agenda.destroy', [$conference->slug, $slot->id]) }}">
            @csrf
            @if ($on) @method('DELETE') @endif
            @if ($agenda['mine'])<input type="hidden" name="mine" value="1">@endif
            <button type="submit" class="x-save x-agbtn" aria-pressed="{{ $on ? 'true' : 'false' }}" aria-label="{{ $on ? 'Remove from my agenda: ' : 'Add to my agenda: ' }}{{ $title }}" title="{{ $on ? 'In my agenda' : 'Add to my agenda' }}"><span data-ag-on @if (! $on) hidden @endif><x-icon name="check" /></span><span data-ag-off @if ($on) hidden @endif><x-icon name="plus" /></span></button>
        </form>
    @elseif ($showGuest)
        <span>
            <a href="{{ route('login') }}" class="x-save x-agbtn" data-agenda-guest-link aria-label="Sign in to add to my agenda: {{ $title }}" title="Sign in to add to my agenda"><x-icon name="plus" /></a>
            <button type="button" hidden class="x-save x-agbtn" data-agenda-guest data-slot="{{ $slot->id }}" data-title="{{ $title }}" data-start="{{ $slot->starts_at->copy()->utc()->format('Y-m-d\TH:i:s\Z') }}" data-end="{{ $slot->ends_at->copy()->utc()->format('Y-m-d\TH:i:s\Z') }}" data-time="{{ $slot->startsIn($conference->timezone)->format('H:i') }}" data-room="{{ $slot->room?->name }}" aria-pressed="false" aria-label="Add to my agenda: {{ $title }}" title="Add to my agenda"><span data-ag-on hidden><x-icon name="check" /></span><span data-ag-off><x-icon name="plus" /></span></button>
        </span>
    @else
        <span></span>
    @endif
</li>
