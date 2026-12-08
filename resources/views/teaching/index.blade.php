@extends('layouts.site', ['nav' => 'teaching', 'title' => 'Teaching library', 'description' => 'Lectures on esports research, prepared for the classroom. Free to use, for one seminar or a whole course.'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Teaching library</h1>
                <p>Lectures on esports research, prepared for the classroom. Free to use, for one seminar or a whole course.</p>
                <div class="hero-buttons">
                    <a href="#sec-units" class="btn btn-primary btn-lg">Browse teaching units</a>
                    @if ($series)
                        <a href="#sec-autumn" class="btn btn-outline btn-lg">Autumn series {{ $series->year }}</a>
                    @endif
                </div>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack" style="gap:3rem">
        @if ($series)
            <section>
                <h2 class="x-h2">Two ways to use it</h2>
                <div class="x-two" style="gap:1.5rem;align-items:stretch">
                    <a href="#sec-units" class="action-card focus-ring">
                        <span class="action-icon"><x-icon name="book" /></span>
                        <h3>Pick a single teaching unit</h3>
                        <p>One lecture for your next seminar, at any time of the year. Recording, readings, questions and a teacher guide in one package.</p>
                        <span class="action-link">Browse the units <x-icon name="arrow" class="x-ic-sm" /></span>
                    </a>
                    <a href="#sec-autumn" class="action-card focus-ring">
                        <span class="action-icon"><x-icon name="cal" /></span>
                        <h3>Follow the autumn series</h3>
                        <p>Every autumn, six live lectures, one every two weeks. Join with your class and, if you like, run it as a 5 ECTS course.</p>
                        <span class="action-link">See the autumn series <x-icon name="arrow" class="x-ic-sm" /></span>
                    </a>
                </div>
            </section>
        @endif

        <section id="sec-units" class="x-anchor">
            @if ($anyUnit)
                <div class="x-row x-between" style="margin-bottom:1rem">
                    <h2 class="x-h2" style="margin:0">Teaching units</h2>
                    <form method="GET" action="{{ route('teaching.index') }}#sec-units" class="x-filters">
                        <label class="x-select" for="tu-topic"><span>Topic</span>
                            <select id="tu-topic" name="topic">
                                <option value="">All topics</option>
                                @foreach ($topics as $t)
                                    <option value="{{ $t }}" @selected($t === $topic)>{{ $t }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="x-select" for="tu-level"><span>Level</span>
                            <select id="tu-level" name="level">
                                <option value="">All levels</option>
                                @foreach (\App\Http\Controllers\TeachingController::LEVEL_FILTERS as $l)
                                    <option value="{{ $l }}" @selected($l === $level)>{{ $l }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="x-chip" for="tu-ready"><input type="checkbox" id="tu-ready" name="ready" value="1" @checked($ready)> Ready units only</label>
                        <button class="btn btn-outline x-btn-sm" type="submit">Show</button>
                    </form>
                </div>

                @if ($units->isEmpty())
                    <div class="x-empty">No unit fits these filters.</div>
                @else
                    <div class="quick-actions-grid">
                        @foreach ($units as $unit)
                            <a href="{{ url('teaching/'.$unit->slug) }}" class="action-card focus-ring">
                                <div class="x-item-tags" style="margin:0 0 .5rem">
                                    @if ($unit->status === \App\Models\TeachingUnit::READY)
                                        <span class="x-tag"><x-icon name="check" />Teaching unit ready</span>
                                    @else
                                        <span class="x-tag x-grey">Recording available, unit in preparation</span>
                                    @endif
                                </div>
                                <h3>{{ $unit->title }}</h3>
                                <p>{{ $unit->speaker_line }}</p>
                                <div class="x-item-tags" style="margin:0 0 .25rem">
                                    <span class="x-tag x-grey">{{ $unit->topic }}</span>
                                    <span class="x-tag x-grey">{{ $unit->level }}</span>
                                    @if ($unit->recording_minutes)
                                        <span class="x-tag x-grey">{{ (int) $unit->recording_minutes }}-minute recording</span>
                                    @endif
                                    <span class="x-tag x-grey">Plans for 45, 60 and 90 minutes</span>
                                </div>
                                <span class="action-link">{{ $unit->status === \App\Models\TeachingUnit::READY ? 'Open the teaching unit' : 'Open the recording' }} <x-icon name="arrow" class="x-ic-sm" /></span>
                            </a>
                        @endforeach
                    </div>
                @endif
                <p class="x-small x-muted" style="margin:1rem 0 0">A recording can be online before its teaching unit is ready. The label on each card says which you get.</p>
            @else
                <h2 class="x-h2">Teaching units</h2>
                <p class="x-empty">The first teaching units are being prepared.</p>
            @endif
            <div class="x-card" style="margin-top:1rem">
                <h3>How a live lecture becomes a unit</h3>
                <p class="x-small" style="margin:0">A live lecture of the autumn series runs 30 to 45 minutes. The recording goes into the unit as it is, with nothing cut. Chapters mark its parts by time, and the transcript jumps to any moment. For a short class, students watch the lecture beforehand, or the teacher shows one chapter.</p>
            </div>
        </section>

        @if ($series)
            @php
                $tags = [
                    \App\Teaching\LectureStage::UPCOMING => ['Live lecture scheduled', false],
                    \App\Teaching\LectureStage::LIVE => ['Live', true],
                    \App\Teaching\LectureStage::RECORDING => ['Recording available', true],
                    \App\Teaching\LectureStage::UNIT => ['Teaching unit ready', true],
                ];
                $across = $series->acrossLines();
            @endphp
            <section id="sec-autumn" class="x-anchor">
                <div class="x-row x-between" style="margin-bottom:.5rem">
                    <h2 class="x-h2" style="margin:0">Autumn series {{ $series->year }}</h2>
                    <span class="x-small x-muted">{{ $series->schedule_note }}</span>
                </div>
                <p class="x-muted" style="max-width:46rem">For bachelor and master students. A class watches live and puts questions in the chat, or watches the recording later. After the series, the lectures stay in the library as teaching units.</p>
                <div class="x-row" style="margin-bottom:1.25rem">
                    <a href="{{ route('teaching.guide') }}" class="btn btn-outline x-btn-sm">Run it as a course: the guide</a>
                    <a href="{{ url('/events?kind=Lecture') }}" class="btn btn-outline x-btn-sm">Dates in the calendar</a>
                </div>
                <ol class="x-list x-numbered">
                    @foreach ($lectures as $lecture)
                        @php $tag = $tags[$stages[$lecture->number]] ?? null; $questions = $lecture->questionLines(); @endphp
                        <li class="x-item">
                            <div class="x-item-row">
                                <a class="x-item-main" href="{{ route('teaching.series.lecture', [$series->year, $lecture->number]) }}">
                                    <span class="x-item-meta">Lecture {{ $lecture->number }} · {{ $lecture->dayText() }}</span>
                                    <span class="x-item-title">{{ $lecture->shownTitle() }}</span>
                                    <span class="x-item-by">{{ $lecture->hasPublicSpeaker() ? $lecture->public_speaker : 'Speaker to be announced' }}</span>
                                    @if ($tag)
                                        <span class="x-item-tags"><span class="x-tag">@if ($tag[1])<x-icon name="check" />@endif{{ $tag[0] }}</span></span>
                                    @endif
                                </a>
                                <span class="x-item-side"><x-icon name="arrow" /></span>
                            </div>
                            @if ($lecture->hasPublicSpeaker())
                                <p class="x-small x-muted x-lq" style="margin-top:.5rem">Questions to discuss follow with the teaching materials.</p>
                            @elseif ($questions !== [])
                                <details class="x-details x-lq">
                                    <summary>Questions to discuss</summary>
                                    <ul class="x-small x-botlist">@foreach ($questions as $q)<li>{{ $q }}</li>@endforeach</ul>
                                </details>
                            @endif
                        </li>
                    @endforeach
                </ol>
                @if ($across !== [])
                    <div class="x-card" style="margin-top:1rem">
                        <h3>Across the series: questions for the essay</h3>
                        <ul class="x-small x-botlist" style="margin-bottom:0">@foreach ($across as $q)<li>{{ $q }}</li>@endforeach</ul>
                    </div>
                @endif
            </section>
        @endif
        <section id="sec-give">
            <h2 class="x-h2">Give a lecture</h2>
            <div class="x-two" style="gap:1.5rem;align-items:stretch">
                <a href="{{ route('teaching.propose') }}" class="action-card focus-ring">
                    <span class="action-icon"><x-icon name="mic" /></span>
                    <h3>Propose a lecture</h3>
                    <p>You have a topic for the next autumn series. Tell us about it. The lecture team reviews every proposal, and ERN helps you build the teaching package.</p>
                    <span class="action-link">To the proposal form <x-icon name="arrow" class="x-ic-sm" /></span>
                </a>
            </div>
            <p class="x-small" style="margin:1rem 0 0">Already proposed or presenting? <a href="{{ route('teaching.my-lectures') }}">Open “My lectures”</a> for your proposals, the feedback and your materials.</p>
        </section>
    </div>
@endsection
