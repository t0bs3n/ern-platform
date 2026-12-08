@php
    // The course facts. One list feeds the page and the copyable text, so they cannot drift apart.
    $course = [
        ['Credits', '5 ECTS, an optional course'],
        ['Lectures', 'Six every autumn, one every two weeks'],
        ['Attendance', 'At least five of the six lectures'],
        ['Assessment', 'One essay that draws on the lectures and the topics of the speakers'],
        ['Workload', '130 hours'],
        ['Speakers', 'Academic and industry speakers, mainly from the ERN'],
    ];
    $work = [
        ['Six lectures, live or recorded', '6 × 2 hours', 12],
        ['Preparation: the reading list of each lecture', '6 × 6 hours', 36],
        ['A reflection note after each lecture', '6 × 2 hours', 12],
        ['Six seminars at your university', '6 × 2 hours', 12],
        ['The essay: reading, drafting, writing', '', 58],
    ];
    $essay = [
        ['Understanding', 'Explains the concepts and issues of the lectures correctly and in own words.'],
        ['Across the speakers', 'Shows where speakers agree, differ or complete each other.'],
        ['Critical evaluation', 'Weighs arguments and evidence, with scholarly literature beyond the lectures.'],
        ['Own position', 'Reaches an evidence-informed view on where the field is heading.'],
    ];
    $credits = [
        ['Europe', 'ECTS', '5 ECTS'],
        ['United Kingdom', 'CATS credits', '10 credits'],
        ['United States', 'Semester credit hours', 'About 2.5, offered as a 2 or 3 credit course'],
        ['Any system', 'Share of a full-time year', 'One twelfth of a year'],
    ];
    $objectives = [
        'Explain key concepts, theories, and contemporary issues presented by academic and industry experts within the thematic study module.',
        'Analyze the perspectives presented by different speakers, identifying convergences, divergences, and complementary viewpoints.',
        'Investigate emerging trends, innovations, and challenges highlighted in the lecture series and their implications for the field.',
        'Critically evaluate the arguments, evidence, and assumptions presented by guest speakers.',
        'Assess the significance and applicability of different perspectives for advancing knowledge, practice, and innovation within the field.',
        'Critique contemporary developments and debates discussed during the lecture series using relevant scholarly literature and theoretical frameworks.',
        'Develop interdisciplinary interpretations of complex issues by integrating diverse viewpoints from research and practice.',
        'Create evidence-informed reflections on future directions, challenges, and opportunities emerging from the topics discussed during the lecture series.',
    ];
    $total = array_sum(array_column($work, 2));
    $courseText = 'Lecture Series (5 ECTS)'."\n\n"
        .implode("\n", array_map(fn ($c) => $c[0].': '.$c[1], $course))
        ."\n\nWorkload (".$total." hours)\n"
        .implode("\n", array_map(fn ($w) => '- '.$w[0].': '.$w[2].' hours', $work))
        ."\n\nEssay\nAbout 3,000 words. The student takes one question of the field and answers it with at least three of the lectures and with scholarly literature. It is an argument, not a summary of the lectures.\n"
        .implode("\n", array_map(fn ($e) => '- '.$e[0].': '.$e[1], $essay))
        ."\n\nLearning objectives\nBy the end of this course, students will be able to:\n"
        .implode("\n", array_map(fn ($o) => '- '.$o, $objectives));
    $sections = [['glance', 'At a glance'], ['semester', 'The semester'], ['workload', 'Workload'], ['essay', 'The essay'], ['credits', 'Credits'], ['roles', 'Who does what']];
@endphp
@extends('layouts.site', ['nav' => 'teaching', 'title' => 'The autumn series as a course', 'description' => 'A guide for teachers who want to offer the ERN autumn lecture series as a course at their university.'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('teaching.index') }}">Teaching library</a></li><li aria-current="page">Course guide</li></ol></nav>
                <h1>The autumn series as a course</h1>
                <p>A guide for teachers who want to offer the ERN autumn lecture series as a course at their university.</p>
            </div>
        </div>
    </section>
    <x-subnav :items="$sections" />
    <div class="container-ern content-wrap">
        <div class="x-cols x-side-first">
            <div class="x-stack" style="gap:2.5rem">
                <section>
                    <h2 id="sec-glance" class="x-h2 x-anchor">At a glance</h2>
                    <dl class="x-facts">
                        @foreach ($course as [$term, $text])
                            <div><dt>{{ $term }}</dt><dd>{{ $text }}</dd></div>
                        @endforeach
                    </dl>
                    <details class="x-details" style="margin-top:1rem">
                        <summary>The eight learning objectives</summary>
                        <p class="x-small x-muted" style="margin:.75rem 0 .5rem">By the end of this course, students will be able to:</p>
                        <ul class="x-small x-botlist">
                            @foreach ($objectives as $objective)
                                <li>{{ $objective }}</li>
                            @endforeach
                        </ul>
                    </details>
                </section>

                <section>
                    <h2 id="sec-semester" class="x-h2 x-anchor">How the semester runs</h2>
                    <p class="x-muted">Lectures and seminars take turns, week by week. The ERN provides the lecture, your university holds the seminar.</p>
                    <ol class="x-timeline">
                        @foreach ([
                            ['Before each lecture', 'Students read the texts of the reading list and note two questions.'],
                            ['Lecture week', 'The lecture runs live on ERN Live, with questions in the chat. Who cannot attend watches the recording.'],
                            ['After the lecture', 'Each student writes a short reflection note of about 200 words.'],
                            ['Seminar week', 'Your group discusses the lecture with the prepared questions.'],
                            ['After the sixth lecture', 'Students write the essay. A deadline about four weeks later is a suggestion.'],
                        ] as [$when, $what])
                            <li><strong>{{ $when }}</strong><span>{{ $what }}</span></li>
                        @endforeach
                    </ol>
                </section>

                <section>
                    <h2 id="sec-workload" class="x-h2 x-anchor">Workload: {{ $total }} hours</h2>
                    <div class="x-table">
                        <table class="x-plaintable">
                            <thead><tr><th>What students do</th><th>How it adds up</th><th>Hours</th></tr></thead>
                            <tbody>
                                @foreach ($work as [$what, $sum, $hours])
                                    <tr><td>{{ $what }}</td><td>{{ $sum }}</td><td>{{ $hours }}</td></tr>
                                @endforeach
                                <tr><td><strong>Total</strong></td><td></td><td><strong>{{ $total }}</strong></td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section>
                    <h2 id="sec-essay" class="x-h2 x-anchor">What the essay means</h2>
                    <p>The essay is the one assessed piece of work. The student takes one question of the field and answers it with at least three of the lectures and with scholarly literature. It is an argument, not a summary of the lectures. The reflection notes are its raw material.</p>
                    <dl class="x-facts" style="margin-bottom:1rem">
                        <div><dt>Length</dt><dd>About 3,000 words</dd></div>
                        <div><dt>Sources</dt><dd>At least three lectures, plus scholarly literature</dd></div>
                        <div><dt>Question</dt><dd>Chosen by the student, agreed with the course lead</dd></div>
                    </dl>
                    <h3 style="font-size:1.0625rem;margin-bottom:.5rem">What a good essay shows</h3>
                    <dl class="x-facts x-small">
                        @foreach ($essay as [$term, $text])
                            <div><dt>{{ $term }}</dt><dd>{{ $text }}</dd></div>
                        @endforeach
                    </dl>
                    {{-- The mockup links to #sec-autumn. That place does not exist on /teaching before R3-12, and R3-12 hides it when no series is shown. Until then the link goes to the page itself. --}}
                    <p class="x-small x-muted" style="margin-top:.75rem">The four points follow the learning objectives. Example questions: “Across the series: questions for the essay” on the <a href="{{ route('teaching.index') }}">teaching library page</a>.</p>
                </section>

                <section>
                    <h2 id="sec-credits" class="x-h2 x-anchor">Credits in other systems</h2>
                    <div class="x-table">
                        <table class="x-plaintable">
                            <thead><tr><th>Where</th><th>System</th><th>This course</th></tr></thead>
                            <tbody>
                                @foreach ($credits as [$where, $system, $value])
                                    <tr><td>{{ $where }}</td><td>{{ $system }}</td><td>{{ $value }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="x-small x-muted" style="margin:0">One ECTS credit usually counts as two UK credits, and two ECTS credits as one US semester credit. These are conventions, not rules: the university that awards the credit decides. The workload of {{ $total }} hours and the share of the year are the safest basis.</p>
                </section>

                <section>
                    <h2 id="sec-roles" class="x-h2 x-anchor">Who does what</h2>
                    <div class="x-two" style="gap:1.5rem">
                        <div class="x-card">
                            <h3>The ERN provides</h3>
                            <ul class="x-small x-botlist" style="margin:0">
                                <li>The speakers and the theme of the semester</li>
                                <li>The live stream and the recording</li>
                                <li>Transcript, reading list and questions for every lecture</li>
                            </ul>
                        </div>
                        <div class="x-card">
                            <h3>Your university provides</h3>
                            <ul class="x-small x-botlist" style="margin:0">
                                <li>A course lead and the seminars</li>
                                <li>The assessment of the essay</li>
                                <li>The credits and the grade</li>
                                <li>The place in your own study program</li>
                            </ul>
                        </div>
                    </div>
                </section>
            </div>
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h3>Take it with you</h3>
                    <p class="x-small x-muted">The course description with workload, essay and learning objectives, as text for your own course catalog.</p>
                    <button type="button" class="btn btn-primary x-btn-sm" data-copy="course-text" data-copied="The course description is copied." data-blocked="Copying is blocked here. Open the course description as text and select it." hidden>Copy the course description</button>
                    <details class="x-details" style="margin-top:.75rem">
                        <summary>The course description as text</summary>
                        <pre class="x-cite x-pre" id="course-text" style="margin-top:.5rem">{{ $courseText }}</pre>
                    </details>
                </div>
                @if ($example)
                    <div class="x-card">
                        <h3>See one lecture</h3>
                        <p class="x-small x-muted">A full teaching unit: student materials and a teacher guide.</p>
                        <a href="{{ url('teaching/'.$example->slug) }}" class="btn btn-outline x-btn-sm">Open the example unit</a>
                    </div>
                @endif
            </aside>
        </div>
    </div>
@endsection
