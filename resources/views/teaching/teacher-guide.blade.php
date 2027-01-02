@php
    use App\Models\TeachingUnit;
    use App\Teaching\ClassPlan;

    $slug = $unit->slug;
@endphp
@extends('layouts.site', ['nav' => 'teaching', 'title' => 'Teacher guide: '.$unit->title])

@push('head')
    <link rel="canonical" href="{{ route('teaching.teacher', $slug) }}">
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
        <div class="x-row" style="margin-bottom:1.5rem">
            <a href="{{ route('teaching.show', $slug) }}#st-watch" class="btn btn-outline">Preview the lecture</a>
        </div>

        <article class="x-stack" style="gap:1.25rem;max-width:56rem">
            <nav class="x-tabs" aria-label="This unit">
                <a class="x-tab" href="{{ route('teaching.show', $slug) }}">Student materials</a>
                <a class="x-tab" href="{{ route('teaching.teacher', $slug) }}" aria-current="page">Teacher guide</a>
            </nav>

            @if ($unit->status !== TeachingUnit::READY)
                <div class="x-card x-notice" role="status"><x-icon name="clock" /><div><strong>The teacher guide for this unit is in preparation</strong><p class="x-small" style="margin:.125rem 0 0">{{ $hasTranscript ? 'The recording, the transcript and the reading list are ready.' : 'The recording and the reading list are ready.' }} What you see below is the standard guide.</p></div></div>
            @endif

            <div class="x-card">
                <div class="x-row x-between" style="margin-bottom:.75rem">
                    <h2 style="margin:0;font-size:1.125rem" id="plan-h">Class plan</h2>
                    <nav aria-label="Length of the class"><div class="x-chips">
                        @foreach (ClassPlan::LENGTHS as $option)
                            <a class="x-chip" href="{{ route('teaching.teacher', ['slug' => $slug, 'plan' => $option]) }}"@if ($option === $length) aria-current="page"@endif>{{ $option }} minutes</a>
                        @endforeach
                    </div></nav>
                </div>
                <div class="x-table" style="margin:0"><table class="x-plaintable" aria-labelledby="plan-h"><tbody>
                    <tr><th scope="row" style="white-space:nowrap;color:inherit">Before class</th><td>{{ implode('. ', $plan['before']) }}.</td></tr>
                    @foreach ($plan['rows'] as [$when, $what])
                        <tr><th scope="row" style="white-space:nowrap;color:inherit">{{ $when }}</th><td>{{ $what }}</td></tr>
                    @endforeach
                </tbody></table></div>
                @if ($minutes > 0)
                    <p class="x-small x-muted" style="margin:.75rem 0 0">The recording runs {{ $minutes }} minutes and is used in full. To show only a passage, jump to it with the chapters or through the transcript on the student page.</p>
                @endif
            </div>

            <div class="x-card">
                <h2 style="margin:0 0 .75rem;font-size:1.125rem">Before the class</h2>
                @php
                    $checks = array_values(array_filter([
                        $minutes > 0 ? 'Watch the recording once ('.$minutes.' minutes)' : 'Watch the recording once',
                        $readings > 0 ? 'Read the '.$readings.' essential reading'.($readings === 1 ? '' : 's') : null,
                        'Send students the readings and the two questions to prepare',
                        'Choose the seminar questions you want to use',
                        'For 90 minutes: print or share the worksheet',
                    ]));
                @endphp
                <ul class="x-checklist">
                    @foreach ($checks as $n => $text)
                        <li><label class="x-check" for="ck-{{ $n }}"><input type="checkbox" id="ck-{{ $n }}"><span>{{ $text }}</span></label></li>
                    @endforeach
                </ul>
            </div>

            @if (filled($unit->activity))
                <div class="x-card"><h2 style="margin:0 0 .75rem;font-size:1.125rem">Activity</h2><p style="margin:0">{{ $unit->activity }}</p></div>
            @endif

            <div class="x-card">
                <h2 style="margin:0 0 .75rem;font-size:1.125rem">Tips for the discussion</h2>
                <ul class="x-small x-botlist" style="margin:0"><li>Start with what students wrote down before the lecture. It shows what changed.</li><li>Ask for the evidence behind a claim before asking for opinions.</li><li>Close with one open question the lecture did not answer.</li></ul>
            </div>

            <div class="x-card">
                <h2 style="margin:0 0 .75rem;font-size:1.125rem">Optional assessment</h2>
                <p class="x-small" style="margin:0">A reflection note of about 200 words, or a written answer to one seminar question. Inside the autumn course, only the essay at the end is graded. <a href="{{ route('teaching.guide') }}#sec-essay">What the essay means</a></p>
            </div>

            @if ($abstract !== null)
                <div class="x-card">
                    <h2 style="margin:0 0 .75rem;font-size:1.125rem">Optional</h2>
                    <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('conferences.abstract', [$abstract->conference->slug, $abstract->id]) }}">The abstract with all references</a></p>
                </div>
            @endif

            <div class="x-card">
                <h2 style="margin:0 0 .75rem;font-size:1.125rem">What you may do with the materials</h2>
                <dl class="x-facts x-small">
                    <div><dt>Recording</dt><dd>Show it or link to it. Do not upload it elsewhere.</dd></div>
                    <div><dt>Slides</dt><dd>{{ $slideText }}</dd></div>
                    <div><dt>Questions, worksheet, guide</dt><dd>Free to adapt, with a reference to the ERN Teaching library.</dd></div>
                </dl>
            </div>
        </article>
    </div>
@endsection
