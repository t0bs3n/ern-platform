@php
    $trTotal = count($passages);
    $trLevel = $transcriptLevel ?? 3;
    $allText = $trTotal.' passages.'.($recording ? ' Choose one to jump to that moment.' : '');
@endphp
{{-- The transcript box with its search (R3-07, also used on the abstract page, R4-10). Needs $passages, $matches, $matchCount, $words, $query, $recording (or null), --}}
{{-- $transcriptAction (form address with its anchor), $transcriptParam (q or tq), $transcriptSectionId, $transcriptChecked and optionally $transcriptLevel. --}}
<section class="x-card x-trbox x-anchor" id="{{ $transcriptSectionId }}" aria-label="Transcript">
    <h{{ $trLevel }}>Transcript</h{{ $trLevel }}>
    <form method="GET" action="{{ $transcriptAction }}" role="search" id="tr-form">
        <div class="x-row">
            <div class="x-search" style="min-height:2.75rem;flex:1 1 14rem">
                <x-icon name="search" />
                <label class="x-vh" for="tr-q">Search in the transcript</label>
                <input id="tr-q" type="search" name="{{ $transcriptParam }}" value="{{ $query }}" placeholder="Search in what was said" autocomplete="off" maxlength="100" style="height:2.5rem">
            </div>
            <button type="submit" class="btn btn-outline x-btn-sm">Search</button>
        </div>
    </form>
    <p class="x-filterline" aria-live="polite" id="tr-count" data-all="{{ $allText }}"><span>{{ $words !== [] ? $matchCount.' of '.$trTotal.' passages' : $allText }}</span></p>
    <ol class="x-tr" id="tr-list">
        @foreach ($passages as $i => [$seconds, $text])
            <li{{ $matches[$i] ? '' : ' hidden' }}>
                @if ($recording)
                    <a class="x-tr-seg" href="{{ $recording->watchUrl($seconds) }}" target="_blank" rel="noopener noreferrer" data-t="{{ $seconds }}"><time>{{ \App\Teaching\Time::mmss($seconds) }}</time><span>{{ \App\Support\Highlight::mark($text, $words) }}</span></a>
                @else
                    <div class="x-tr-seg x-tr-plain"><time>{{ \App\Teaching\Time::mmss($seconds) }}</time><span>{{ \App\Support\Highlight::mark($text, $words) }}</span></div>
                @endif
            </li>
        @endforeach
    </ol>
    <div class="x-empty" id="tr-empty" style="padding:1.25rem"{{ $matchCount > 0 ? ' hidden' : '' }}>Not said in this talk.</div>
    <p class="x-small x-muted" style="margin:0">{{ $transcriptChecked ? 'Transcript status: checked by a person.' : 'Transcript status: made automatically, not yet checked by a person.' }}</p>
</section>
