@php
    use App\Teaching\Time;

    $providerName = $recording && $recording->provider === \App\Teaching\Recording::YOUTUBE ? 'YouTube' : 'Twitch';
@endphp
{{-- The player box and the chapters of a unit (R3-07). Also used by the lecture page (R3-12). Needs $unit (title; the abstract page passes $playerTitle instead), $recording (or null) and $chapters. Optional: $playerTitle, $preparationNote. --}}
{{-- Nothing loads from YouTube or Twitch until the visitor presses "Play here" (docs/DECISIONS.md: no third parties on page load). --}}
<div class="x-video" id="unit-player"@if ($recording) data-embed="{{ $recording->embedUrl(0) }}" data-title="Recording: {{ $playerTitle ?? $unit->title }}"@endif>
    <img src="{{ asset('img/hall.jpg') }}" alt="">
    <div class="x-video-over">
        @if ($recording)
            <span class="x-video-cap">The player comes from {{ $providerName }}. It loads only when you start it, and {{ $providerName }} then sets its own cookies.</span>
            <div class="x-row">
                <button type="button" class="btn btn-primary x-btn-sm" data-unit-play hidden>Play here</button>
                <a href="{{ $recording->watchUrl(0) }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline x-btn-sm">Watch on {{ $providerName }}<span class="x-vh"> (opens in a new tab)</span></a>
            </div>
        @else
            <strong>{{ $preparationText ?? 'The recording of this unit is in preparation.' }}</strong>
            @if (filled($preparationNote ?? null))<span class="x-video-cap">{{ $preparationNote }}</span>@endif
        @endif
    </div>
</div>

@if ($chapters !== [])
    <div class="x-card">
        <h{{ $chaptersLevel ?? 3 }} class="x-card-h">Chapters</h{{ $chaptersLevel ?? 3 }}>
        <p class="x-small x-muted">Jump to a part. The recording is not cut: it plays on from there.</p>
        <div class="x-chips">
            @foreach ($chapters as [$seconds, $chapterTitle])
                @if ($recording)
                    <a class="x-chip" href="{{ $recording->watchUrl($seconds) }}" target="_blank" rel="noopener noreferrer" data-t="{{ $seconds }}">{{ Time::clock($seconds) }} {{ $chapterTitle }}<span class="x-vh"> (opens in a new tab)</span></a>
                @else
                    <span class="x-chip">{{ Time::clock($seconds) }} {{ $chapterTitle }}</span>
                @endif
            @endforeach
        </div>
    </div>
@endif
