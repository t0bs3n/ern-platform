{{-- One talk or item of the program (R4-13). Only a public abstract is linked; an item shows its title and speaker line.
     R4-14 puts the agenda button (a small form) at the end of this row. --}}
<li>
    {{ \App\Conference\ProgramPage::time($slot->starts_at, $conference) }}
    <div>
        @if ($slot->isTalk())
            <a href="{{ route('conferences.abstract', [$conference->slug, $slot->conference_abstract_id]) }}">{{ $slot->conferenceAbstract->title }}</a>
            <span class="x-small x-muted">{{ $slot->conferenceAbstract->byline }}@if ($slot->conferenceAbstract->format === 'panel') · Panel @endif</span>
        @else
            <span style="font-weight:500;display:block">{{ $slot->title }}</span>
            @if (filled($slot->speaker_line))<span class="x-small x-muted">{{ $slot->speaker_line }}</span>@endif
        @endif
    </div>
    <span></span>
</li>
