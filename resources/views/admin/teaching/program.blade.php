@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Autumn program | Teaching | Admin area'])

@section('panel')
    @include('admin.teaching._nav', ['part' => 'program'])
    <div class="x-stack" style="gap:1.5rem">
        @if ($series === null)
            @if ($all->isEmpty())
                <div class="x-empty">No series yet.</div>
            @endif
            @include('admin.teaching._series-form', ['series' => null])
        @else
            <div class="x-row x-between" style="max-width:44rem">
                <form class="x-row" method="GET" action="{{ route('admin.teaching.program') }}">
                    <label class="x-field" for="f-year-pick">
                        <span>Series</span>
                        <select class="x-input" id="f-year-pick" name="year">
                            @foreach ($all as $option)
                                <option value="{{ $option->year }}" @selected($option->id === $series->id)>{{ $option->year }}{{ $option->status === 'published' ? '' : ' (draft)' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="btn btn-outline x-btn-sm" type="submit">Show</button>
                </form>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.program', ['new' => 1]) }}">New series</a>
            </div>

            <div class="x-card x-stack" style="gap:.75rem;max-width:44rem">
                <p style="margin:0"><strong>{{ $series->isPublished() ? 'Published on '.$series->published_at->format('j F Y') : 'Draft' }}</strong></p>
                @if ($series->isPublished())
                    <p class="x-small" style="margin:0">This series is public. Changes to dates and topics show on the site at once.</p>
                    <form method="POST" action="{{ route('admin.teaching.program.draft', $series) }}">
                        @csrf
                        <button class="btn btn-outline x-btn-sm" type="submit">Back to draft</button>
                    </form>
                @else
                    <p class="x-small x-muted" style="margin:0">Nothing is public until you publish the series.</p>
                    <form method="POST" action="{{ route('admin.teaching.program.publish', $series) }}">
                        @csrf
                        <button class="btn btn-primary x-btn-sm" type="submit">Publish the series</button>
                    </form>
                @endif
            </div>

            @include('admin.teaching._series-form', ['series' => $series])

            <div class="x-stack" style="gap:1rem">
                <h2 class="x-h2" style="margin:0">Lectures of {{ $series->year }}</h2>
                @if ($series->lectures->isEmpty())
                    <div class="x-empty">No lectures yet.</div>
                @else
                    @if (session('mail_failed'))
                        <div class="x-notice" style="padding:0" role="alert"><x-icon name="x" /><div><strong>Some e-mails to speakers could not be sent.</strong></div></div>
                    @endif
                    <div class="x-card x-notice" role="status">
                        <x-icon :name="$plan['differs'] ? 'pen' : 'check'" />
                        <div>
                            <strong>{{ $plan['differs'] ? 'The draft differs from the public program' : ($series->isPublished() ? 'The public program matches this plan' : 'Nothing is public yet') }}</strong>
                            @if ($plan['differs'])
                                <p class="x-small" style="margin:.125rem 0 .5rem">Visitors still see the published version. Check the preview, then publish. Publishing changes the Teaching page, the lecture pages and the events calendar. The speakers of newly listed lectures get an e-mail, nobody else.</p>
                                <div class="x-row">
                                    @if ($series->isPublished())
                                        <form method="POST" action="{{ route('admin.teaching.program.publish-program', $series) }}">
                                            @csrf
                                            <input type="hidden" name="plan" value="{{ $plan['fingerprint'] }}">
                                            <button class="btn btn-primary x-btn-sm" type="submit">Publish the program</button>
                                        </form>
                                    @else
                                        <span class="x-small">Publish the series first, then the program.</span>
                                    @endif
                                    <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.program', ['year' => $series->year, 'preview' => 1]) }}"@if ($plan['previewing']) aria-current="true"@endif>Preview the public list</a>
                                </div>
                            @else
                                @if ($series->isPublished())
                                    <p class="x-small" style="margin:.125rem 0 0">What you see here is what visitors see on the Teaching page and in the events calendar.</p>
                                    <a class="x-small" href="{{ url('/teaching').'#sec-autumn' }}">See it on the Teaching page</a>
                                @else
                                    <p class="x-small" style="margin:.125rem 0 0">Visitors see this plan when you publish the series.</p>
                                @endif
                                @if ($plan['missing'])
                                    <p class="x-small" style="margin:.5rem 0 0">{{ \App\Teaching\ProgramPlan::AGREEMENT_MISSING }} Such proposals are left out of the public list.</p>
                                    <a class="x-small" href="{{ route('admin.teaching.program', ['year' => $series->year, 'preview' => 1]) }}"@if ($plan['previewing']) aria-current="true"@endif>Preview the public list</a>
                                @endif
                            @endif
                        </div>
                    </div>
                    @if ($plan['previewing'])
                        <div class="x-mail">
                            <p class="x-small x-muted" style="margin:0 0 .375rem">Preview: the public list after publishing</p>
                            <ol class="x-small" style="margin:0;padding-left:1.25rem">
                                @foreach ($plan['preview'] as $entry)
                                    <li>{{ $entry['date'] }}: @if ($entry['title'] !== null)<strong>{{ $entry['title'] }}</strong>, {{ $entry['speaker'] }}@else{{ $entry['topic'] }}, speaker to be announced @endif @if ($entry['missing'])<br><strong>{{ \App\Teaching\ProgramPlan::AGREEMENT_MISSING }}</strong>@endif</li>
                                @endforeach
                            </ol>
                        </div>
                    @endif
                    <div class="x-table">
                        <table class="x-plaintable" style="min-width:56rem">
                            <thead><tr><th>Date</th><th>Lecture</th><th>Speaker</th><th>ERN owner</th><th>Step</th><th>Public</th><th><span class="x-vh">Actions</span></th></tr></thead>
                            <tbody>
                                @foreach ($plan['rows'] as $row)
                                    @php($lecture = $row['lecture'])
                                    @php($proposal = $row['proposal'])
                                    <tr>
                                        <td>{{ $lecture->whenText() }}</td>
                                        <td>
                                            <span class="x-small x-muted">Lecture {{ $lecture->number }}</span><br>
                                            @if ($proposal !== null)
                                                <a class="x-link" href="{{ route('admin.teaching.proposals.show', $proposal) }}"><strong>{{ $proposal->title }}</strong></a>
                                            @else
                                                <span class="x-muted">Open slot: {{ $lecture->topic }}</span>
                                            @endif
                                            @if ($row['ahead'] && $row['missing'])
                                                <br><span class="x-small"><strong>{{ \App\Teaching\ProgramPlan::AGREEMENT_MISSING }}</strong></span>
                                            @endif
                                            @if ($lecture->teachingUnit !== null)
                                                <br><span class="x-small x-muted">Teaching unit: {{ $lecture->teachingUnit->title }}</span>
                                            @endif
                                        </td>
                                        <td>@if ($proposal !== null){{ $proposal->name }}@else<span class="x-muted">To be found</span>@endif</td>
                                        <td>{{ $proposal?->owner?->full_name }}</td>
                                        <td>{{ $proposal !== null ? \App\Models\LectureProposal::STEPS[(int) $proposal->step] : '' }}</td>
                                        <td>@if (! $row['ahead'])Took place @elseif ($row['differs'])<strong>Draft only</strong>@elseif (! $series->isPublished())Not yet @else Yes @endif</td>
                                        <td>
                                            <div class="x-row">
                                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.program.lectures.edit', $lecture) }}">Edit<span class="x-vh"> lecture {{ $lecture->number }}</span></a>
                                                <form method="POST" action="{{ route('admin.teaching.program.lectures.destroy', $lecture) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button class="btn btn-outline x-btn-sm" type="submit">Remove<span class="x-vh"> lecture {{ $lecture->number }}</span></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="x-small x-muted" style="margin:0">A proposal enters the draft when it is scheduled. Its date is set in the proposal.</p>
                @endif
            </div>

            <form class="x-card x-stack" style="gap:1rem;max-width:44rem" method="POST" novalidate action="{{ route('admin.teaching.program.lectures.store', $series) }}">
                @csrf
                <h2 class="x-card-h" style="margin:0">Add a lecture</h2>
                @include('admin.teaching._lecture-fields', ['lecture' => null])
                <div class="x-row"><button class="btn btn-primary" type="submit">Add the lecture</button></div>
            </form>
        @endif
    </div>
@endsection
