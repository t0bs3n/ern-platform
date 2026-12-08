@php
    use App\Database\Citation;
    use App\Models\TeachingUnit;
    use App\Support\Highlight;
    use App\Teaching\Time;

    $slug = $unit->slug;
    $youtube = $recording && $recording->provider === \App\Teaching\Recording::YOUTUBE;
    $providerName = $youtube ? 'YouTube' : 'Twitch';
    $minutes = $unit->recording_minutes === null ? null : (int) $unit->recording_minutes;
    $before = $unit->questionsBeforeLines();
    $seminar = $unit->questionsSeminarLines();
    $outcomes = $unit->outcomeLines();
    $brief = array_filter(['Starting point' => $unit->brief_start, 'Purpose' => $unit->brief_purpose, 'Conclusion' => $unit->brief_conclusion], fn ($v) => filled($v));
    $reflect = ['What did you take for granted before this lecture, and has that changed?', 'Which claim convinced you least, and what evidence would change your mind?', 'Where could you use one idea of the lecture in your own studies or work?'];
    $reflectSeries = ['Where does this lecture agree or disagree with another lecture of the series?', 'Which idea could you use in your essay, and what would you need to read for it?'];
    $total = count($passages);
    $recordedAt = collect([$unit->recorded_on?->format('j F Y'), $unit->recorded_where])->filter(fn ($v) => filled($v))->implode(', ');
    $glance = array_filter([
        'Level' => $unit->level,
        'Prerequisites' => $unit->prerequisites,
        'Recording' => $minutes ? $minutes.' minutes, in full' : null,
        'Watching' => $minutes ? ($minutes > 20 ? 'Before class for 45 minutes, in class for 60 and 90' : 'In class') : null,
        'Class time' => '45, 60 or 90 minutes',
        'Recorded' => $recordedAt,
        'Version' => $unit->published_at ? '1.'.(int) $unit->version_minor.', reviewed '.$unit->published_at->copy()->setTimezone('Europe/Oslo')->format('F Y') : null,
    ], fn ($v) => filled($v));
    $allText = $total.' passages.'.($recording ? ' Choose one to jump to that moment.' : '');
@endphp
@extends('layouts.site', ['nav' => 'teaching', 'title' => $unit->title])

@push('head')
    <link rel="canonical" href="{{ route('teaching.show', $slug) }}">
@endpush

@section('content')
    <div class="container-ern content-wrap x-abstract">
        <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('teaching.index') }}">Teaching library</a></li><li aria-current="page">Teaching unit</li></ol></nav>
        <div class="x-item-tags" style="margin-bottom:.5rem">
            @if ($unit->status === TeachingUnit::READY)
                <span class="x-tag"><x-icon name="check" />Teaching unit ready</span>
            @else
                <span class="x-tag x-grey">Recording available, unit in preparation</span>
            @endif
            <span class="x-tag x-grey">{{ $unit->topic }}</span>
            <span class="x-tag x-grey">{{ $unit->level }}</span>
        </div>
        <h1>{{ $unit->title }}</h1>
        <p class="x-muted x-lead">{{ $unit->speaker_line }}</p>
        {{-- "Get teaching materials" (to #materials) comes with R3-09. --}}
        <div class="x-row" style="margin-bottom:1.5rem">
            <a href="#st-watch" class="btn btn-outline">Preview the lecture</a>
        </div>

        <div class="x-cols x-wide-side">
            <article class="x-stack" style="gap:1.25rem">
                <nav class="x-tabs" aria-label="This unit">
                    <a class="x-tab" href="{{ route('teaching.show', $slug) }}" aria-current="page">Student materials</a>
                    <a class="x-tab" href="{{ url('teaching/'.$slug.'/teacher-guide') }}">Teacher guide</a>
                </nav>

                <div class="x-stack" style="gap:1.25rem">
                    <h2 class="x-h2 x-anchor" id="st-watch" style="margin-top:.5rem">Watch</h2>
                    {{-- Nothing loads from YouTube or Twitch until the visitor presses "Play here" (docs/DECISIONS.md: no third parties on page load). --}}
                    <div class="x-video" id="unit-player"@if ($recording) data-embed="{{ $recording->embedUrl(0) }}" data-title="Recording: {{ $unit->title }}"@endif>
                        <img src="{{ asset('img/hall.jpg') }}" alt="">
                        <div class="x-video-over">
                            @if ($recording)
                                <span class="x-video-cap">The player comes from {{ $providerName }}. It loads only when you start it, and {{ $providerName }} then sets its own cookies.</span>
                                <div class="x-row">
                                    <button type="button" class="btn btn-primary x-btn-sm" data-unit-play hidden>Play here</button>
                                    <a href="{{ $recording->watchUrl(0) }}" target="_blank" rel="noopener noreferrer" class="btn btn-outline x-btn-sm">Watch on {{ $providerName }}<span class="x-vh"> (opens in a new tab)</span></a>
                                </div>
                            @else
                                <strong>The recording of this unit is in preparation.</strong>
                            @endif
                        </div>
                    </div>

                    @if ($chapters !== [])
                        <div class="x-card">
                            <h3>Chapters</h3>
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

                    @if ($brief !== [])
                        <div class="x-card">
                            <h3>In brief</h3>
                            <dl class="x-facts x-small">
                                @foreach ($brief as $label => $value)
                                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                @endforeach
                            </dl>
                        </div>
                    @endif

                    @if ($total > 0)
                        <section class="x-card x-trbox x-anchor" id="st-transcript" aria-label="Transcript">
                            <h3>Transcript</h3>
                            <form method="GET" action="{{ route('teaching.show', $slug) }}#st-transcript" role="search" id="tr-form">
                                <div class="x-row">
                                    <div class="x-search" style="min-height:2.75rem;flex:1 1 14rem">
                                        <x-icon name="search" />
                                        <label class="x-vh" for="tr-q">Search in the transcript</label>
                                        <input id="tr-q" type="search" name="q" value="{{ $query }}" placeholder="Search in what was said" autocomplete="off" maxlength="100" style="height:2.5rem">
                                    </div>
                                    <button type="submit" class="btn btn-outline x-btn-sm">Search</button>
                                </div>
                            </form>
                            <p class="x-filterline" aria-live="polite" id="tr-count" data-all="{{ $allText }}"><span>{{ $words !== [] ? $matchCount.' of '.$total.' passages' : $allText }}</span></p>
                            <ol class="x-tr" id="tr-list">
                                @foreach ($passages as $i => [$seconds, $text])
                                    <li{{ $matches[$i] ? '' : ' hidden' }}>
                                        @if ($recording)
                                            <a class="x-tr-seg" href="{{ $recording->watchUrl($seconds) }}" target="_blank" rel="noopener noreferrer" data-t="{{ $seconds }}"><time>{{ Time::mmss($seconds) }}</time><span>{{ Highlight::mark($text, $words) }}</span></a>
                                        @else
                                            <div class="x-tr-seg x-tr-plain"><time>{{ Time::mmss($seconds) }}</time><span>{{ Highlight::mark($text, $words) }}</span></div>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                            <div class="x-empty" id="tr-empty" style="padding:1.25rem"{{ $matchCount > 0 ? ' hidden' : '' }}>Not said in this talk.</div>
                            <p class="x-small x-muted" style="margin:0">{{ $unit->transcript_checked ? 'Transcript status: checked by a person.' : 'Transcript status: made automatically, not yet checked by a person.' }}</p>
                        </section>
                    @endif

                    <h2 class="x-h2 x-anchor" id="st-read" style="margin-top:.5rem">Read</h2>
                    <div class="x-card">
                        <h3>Essential</h3>
                        @if ($readings->isEmpty())
                            <p class="x-small x-muted">None set.</p>
                        @else
                            <div style="display:grid;gap:.75rem">
                                @foreach ($readings as $reading)
                                    <a href="{{ route('database.show', $reading->slug) }}" class="x-reading" style="font-weight:500">{{ $reading->title }}<span class="x-muted x-small" style="display:block;font-weight:400">{{ Citation::surnames($reading)[0] ?? $reading->authors }} · {{ $reading->year }}@if ($reading->open_access) · open access @endif</span></a>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @if ($before !== [] || $seminar !== [])
                        <h2 class="x-h2 x-anchor" id="st-discuss" style="margin-top:.5rem">Discuss</h2>
                        @if ($before !== [])
                            <div class="x-card">
                                <h3>Before the lecture</h3>
                                <p class="x-small x-muted">To think about while reading. Bring your answers to class.</p>
                                <ol class="x-steps">@foreach ($before as $line)<li>{{ $line }}</li>@endforeach</ol>
                            </div>
                        @endif
                        @if ($seminar !== [])
                            <div class="x-card">
                                <h3>In the seminar</h3>
                                <ol class="x-steps">@foreach ($seminar as $line)<li>{{ $line }}</li>@endforeach</ol>
                            </div>
                        @endif
                    @endif

                    <h2 class="x-h2 x-anchor" id="st-reflect" style="margin-top:.5rem">Reflect</h2>
                    <div class="x-card">
                        <h3>Reflection prompts</h3>
                        <p class="x-small x-muted">After the lecture, answer one of them in about 200 words. They work for this unit alone.</p>
                        <ol class="x-steps">@foreach ($reflect as $line)<li>{{ $line }}</li>@endforeach</ol>
                        <details class="x-details" style="margin-top:1rem">
                            <summary>If you follow the whole autumn series</summary>
                            <p class="x-small x-muted" style="margin:.5rem 0">Two more prompts that link the lectures and prepare the essay.</p>
                            <ol class="x-steps">@foreach ($reflectSeries as $line)<li>{{ $line }}</li>@endforeach</ol>
                        </details>
                    </div>
                </div>
            </article>

            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h3>At a glance</h3>
                    <dl class="x-facts x-small">
                        @foreach ($glance as $label => $value)
                            <div style="grid-template-columns:6.5rem minmax(0,1fr)"><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                </div>
                @if ($outcomes !== [])
                    <div class="x-card">
                        <h3>Students will be able to</h3>
                        <ul class="x-small x-botlist" style="margin:0">@foreach ($outcomes as $line)<li>{{ $line }}</li>@endforeach</ul>
                    </div>
                @endif
            </aside>
        </div>
    </div>
@endsection
