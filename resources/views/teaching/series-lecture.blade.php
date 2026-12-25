@php
    use App\Teaching\LectureStage;

    $title = $lecture->shownTitle();
    $steps = ['Upcoming', 'Live', 'Recording available', 'Teaching unit ready'];
    // The step that is current, or 3 when the lecture is after and has no public unit (steps 1 and 2 done, none current).
    $current = match ($stage) {
        LectureStage::UPCOMING => 0,
        LectureStage::LIVE => 1,
        LectureStage::RECORDING => 2,
        LectureStage::UNIT => 3,
        default => null,
    };
    $done = $stage === LectureStage::AFTER ? 2 : ($current ?? 0);
    $questions = $lecture->questionLines();
    $description = filled($lecture->public_description) ? $lecture->public_description : $lecture->topic_description;
    $address = route('teaching.series.lecture', [$series->year, $lecture->number]);
    $facts = 'grid-template-columns:6.5rem minmax(0,1fr)';
@endphp
@extends('layouts.site', ['nav' => 'teaching', 'title' => $title])

@push('head')
    <link rel="canonical" href="{{ $address }}">
@endpush

@section('content')
    <div class="container-ern content-wrap x-abstract">
        <nav aria-label="Breadcrumb"><ol class="x-crumbs">
            <li><a href="{{ route('teaching.index') }}">Teaching library</a></li>
            <li>@if ($inSection)<a href="{{ route('teaching.index') }}#sec-autumn">Autumn series {{ $series->year }}</a>@else Autumn series {{ $series->year }} @endif</li>
            <li aria-current="page">Lecture {{ $lecture->number }}</li>
        </ol></nav>
        <div class="x-cols">
            <article class="x-stack" style="gap:1.25rem">
                <div>
                    <span class="x-item-meta">Autumn series {{ $series->year }} · Lecture {{ $lecture->number }} of {{ $count }}</span>
                    <h1 style="margin:.25rem 0 .5rem">{{ $title }}</h1>
                    <p class="x-muted x-lead" style="margin:0">{{ $lecture->hasPublicSpeaker() ? $lecture->public_speaker : 'Speaker to be announced' }}</p>
                </div>

                <ol class="x-wf" aria-label="State of this lecture" style="grid-template-columns:repeat(auto-fit,minmax(9rem,1fr));margin:0">
                    @foreach ($steps as $k => $label)
                        <li class="{{ $current === null ? ($k < $done ? 'x-done' : '') : ($k < $current ? 'x-done' : ($k === $current ? 'x-now' : '')) }}"@if ($k === $current) aria-current="step"@endif><span>{{ $k + 1 }}</span>{{ $label }}</li>
                    @endforeach
                </ol>

                @if (filled($description))
                    <p>{{ $description }}</p>
                @endif

                @if ($stage === LectureStage::UPCOMING)
                    <div class="x-card">
                        <h2 class="x-card-h">Before the lecture</h2>
                        <p class="x-small x-muted">Questions to prepare.</p>
                        @if ($lecture->hasPublicSpeaker() || $questions === [])
                            <p class="x-small" style="margin:0">They follow with the teaching materials.</p>
                        @else
                            <ol class="x-steps">@foreach ($questions as $q)<li>{{ $q }}</li>@endforeach</ol>
                        @endif
                    </div>
                @elseif ($stage === LectureStage::LIVE)
                    <div class="x-card x-notice" role="status">
                        <x-icon name="live" />
                        <div>
                            <strong>The lecture is live now</strong>
                            <p class="x-small" style="margin:.125rem 0 .5rem">Watch it on ERN Live. No account is needed to watch.</p>
                            <a href="{{ url('/live') }}" class="btn btn-primary x-btn-sm">Watch on ERN Live</a>
                        </div>
                    </div>
                @elseif ($stage === LectureStage::RECORDING)
                    @include('teaching.partials.watch', ['preparationText' => 'The recording appears on this page soon.', 'chaptersLevel' => 2])
                @elseif ($stage === LectureStage::UNIT)
                    <div class="x-card x-notice" role="status">
                        <x-icon name="check" />
                        <div>
                            <strong>The teaching unit is ready</strong>
                            <p class="x-small" style="margin:.125rem 0 .5rem">Recording, transcript, readings, questions and a teacher guide, in one package.</p>
                            <a href="{{ url('teaching/'.$unit->slug) }}" class="btn btn-primary x-btn-sm">Open the teaching unit</a>
                        </div>
                    </div>
                @else
                    <div class="x-card x-notice" role="status">
                        <x-icon name="clock" />
                        <div><strong>The recording appears on this page soon.</strong></div>
                    </div>
                @endif

                <div class="x-card">
                    <h2 class="x-card-h">How to take part</h2>
                    <dl class="x-facts x-small">
                        <div><dt>Watch</dt><dd>On ERN Live, on this site. You need no account.</dd></div>
                        <div><dt>Ask a question</dt><dd>In the chat, which needs a free Twitch account. Without one, send your question to your teacher beforehand.</dd></div>
                        <div><dt>With a class</dt><dd>Watch together, or let students watch the recording. The <a class="x-u" href="{{ route('teaching.guide') }}">course guide</a> has the details.</dd></div>
                        <div><dt>Afterwards</dt><dd>The full recording appears on this page, then the teaching unit.</dd></div>
                    </dl>
                </div>
            </article>

            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h2 class="x-card-h">When</h2>
                    <p style="margin-bottom:.25rem"><strong>{{ $lecture->whenText() }}</strong></p>
                    <p class="x-small x-muted">About {{ (int) $lecture->minutes }} minutes, then questions.</p>
                    @if ($stage === LectureStage::UPCOMING || $stage === LectureStage::LIVE)
                        <p style="margin:0 0 .75rem"><a class="btn btn-primary x-btn-sm" href="{{ route('teaching.series.calendar', [$series->year, $lecture->number]) }}">Add to calendar</a></p>
                    @endif
                    <p class="x-small" style="margin:0 0 .5rem"><span id="lecture-link">{{ $address }}</span></p>
                    <button type="button" class="btn btn-outline x-btn-sm" data-copy="lecture-link" data-copied="The link is copied." data-blocked="Copying is blocked here. Select the text and copy it." hidden>Copy the link</button>
                    <p class="x-small x-muted" style="margin:.75rem 0 0">The link is permanent. Share it with students now, it still works when the recording is up.</p>
                </div>
                <div class="x-card">
                    <h2 class="x-card-h">For</h2>
                    <dl class="x-facts x-small">
                        <div style="{{ $facts }}"><dt>Level</dt><dd>{{ filled($lecture->public_level) ? $lecture->public_level : 'Bachelor and Master' }}</dd></div>
                        <div style="{{ $facts }}"><dt>Prerequisites</dt><dd>None</dd></div>
                    </dl>
                </div>
            </aside>
        </div>
    </div>
@endsection
