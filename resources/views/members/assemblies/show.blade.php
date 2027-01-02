@extends('layouts.site', ['nav' => 'members', 'title' => $assembly->title])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('members') }}">Member area</a></li><li><a href="{{ route('members.assemblies') }}">General Assemblies</a></li><li aria-current="page">{{ $assembly->dateText() }}</li></ol></nav>
                <h1>{{ $assembly->title }}</h1>
                <p><span class="x-tag @if ($assembly->status === \App\Models\Assembly::ENDED) x-grey @endif">{{ $assembly->memberStatusLabel() }}</span></p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if ($assembly->isOpen())
            <div class="x-row">
                <a class="btn btn-outline x-btn-sm" href="{{ route('members.assemblies.show', $assembly->id) }}">Reload</a>
            </div>
            <div class="x-card x-stays" role="status" hidden data-assembly-notice><p class="x-small" style="margin:0">Something changed. <a class="x-link" href="{{ route('members.assemblies.show', $assembly->id) }}">Reload the page.</a></p></div>
            <span hidden data-assembly-state="{{ route('members.assemblies.state', $assembly->id) }}" data-state="{{ $state }}"></span>
        @endif

        <div class="x-card">
            <dl class="x-facts">
                @php
                    $facts = ['Date' => $assembly->dateText(), 'Time' => $assembly->timeText(), 'Format' => $assembly->formatLabel()];
                    if ($assembly->format !== \App\Models\Assembly::ONLINE && filled($assembly->place)) {
                        $facts['Place'] = $assembly->place;
                    }
                @endphp
                @foreach ($facts as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
                @if ($assembly->format !== \App\Models\Assembly::IN_PERSON && str_starts_with((string) $assembly->video_link, 'https://'))
                    <div><dt>Video link</dt><dd><a class="x-link" href="{{ $assembly->video_link }}" rel="noopener noreferrer">{{ $assembly->video_link }}</a></dd></div>
                @endif
            </dl>
        </div>

        @if ($assembly->agendaItems() !== [])
            <div>
                <h2 class="x-h2">Agenda</h2>
                <ol style="overflow-wrap:anywhere">
                    @foreach ($assembly->agendaItems() as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ol>
            </div>
        @endif

        @if ($errors->has('attendance'))
            <p class="x-small" role="alert" style="margin:0">{{ $errors->first('attendance') }}</p>
        @elseif (session('status'))
            <p class="x-small" role="status" style="margin:0">{{ session('status') }}</p>
        @endif

        @if ($assembly->isOpen())
            <div class="x-card x-stack" style="gap:.75rem" id="attendance">
                <h2 class="x-card-h" style="margin:0">Attendance</h2>
                @if ($mine !== null && $mine->left_at === null)
                    <p style="margin:0">You are on the attendance list.</p>
                    <form method="POST" action="{{ route('members.assemblies.leave', $assembly->id) }}">
                        @csrf
                        <button class="btn btn-outline" type="submit">I am leaving the assembly</button>
                    </form>
                @elseif ($me->membership_end_requested_at !== null)
                    <p style="margin:0">{{ \App\Assembly\Attendance::LEFT_ERN }}</p>
                @else
                    @if ($mine !== null)
                        <p style="margin:0">You left the assembly. Press "I am present" when you are back.</p>
                    @endif
                    <form method="POST" action="{{ route('members.assemblies.present', $assembly->id) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">I am present</button>
                    </form>
                @endif
            </div>
        @endif

        @if ($open !== [])
            <div class="x-stack" id="votes">
                <h2 class="x-h2">Open votes</h2>
                @foreach ($open as $item)
                    @php
                        $vote = $item['vote'];
                        $reason = $item['reason'];
                        $election = $vote->isElection();
                        $unopposed = $vote->isUnopposed();
                        $ticked = $typed[$vote->id] ?? [];
                    @endphp
                    <div class="x-card x-stack" style="gap:.75rem" id="vote-{{ $vote->id }}">
                        <h3 class="x-card-h" style="margin:0">{{ $vote->title }}</h3>
                        @if ($reason === null)
                            <p class="x-small" style="margin:0">Your vote is secret. You cannot change it after casting it.</p>
                            {{-- No member id, no old(): the choice is never kept by the server for the next page. --}}
                            <form method="POST" action="{{ route('members.assemblies.ballot', [$assembly->id, $vote->id]) }}" autocomplete="off" data-ballot class="x-stack" style="gap:.75rem">
                                @csrf
                                @php $refused = $errors->getBag('vote_'.$vote->id)->has('ballot'); @endphp
                                <x-field-error name="ballot" :id="'ballot-'.$vote->id" :bag="'vote_'.$vote->id" />
                                @if ($election)
                                    <fieldset class="x-stack" id="ballot-{{ $vote->id }}" style="gap:.5rem;border:0;padding:0;margin:0" @if ($refused) aria-invalid="true" aria-describedby="ballot-{{ $vote->id }}-err" @endif>
                                        <legend class="x-small">
                                            @if ((int) $vote->places === 1)
                                                You have 1 vote. To give none, press "Abstain".
                                            @else
                                                You have up to {{ (int) $vote->places }} votes, at most one per candidate. You may give fewer. To give none, press "Abstain".
                                            @endif
                                        </legend>
                                        @foreach ($item['candidates'] as $candidate)
                                            <label class="x-check" for="c-{{ $vote->id }}-{{ $candidate->id }}"><input type="checkbox" id="c-{{ $vote->id }}-{{ $candidate->id }}" name="ballot_candidates[]" value="{{ $candidate->id }}" @checked(in_array($candidate->id, $ticked, true))><span>{{ $candidate->name }}</span></label>
                                        @endforeach
                                    </fieldset>
                                    <div class="x-row">
                                        <button class="btn btn-primary" type="submit">Cast my vote</button>
                                        <button class="btn btn-outline" type="submit" name="ballot_abstain" value="1">Abstain</button>
                                    </div>
                                @else
                                    <fieldset class="x-stack" id="ballot-{{ $vote->id }}" style="gap:.5rem;border:0;padding:0;margin:0" @if ($refused) aria-invalid="true" aria-describedby="ballot-{{ $vote->id }}-err" @endif>
                                        <legend class="x-small">{{ $unopposed && $item['candidates']->isNotEmpty() ? 'Do you elect '.$item['candidates']->first()->name.' as '.$vote->title.'?' : 'Your answer' }}</legend>
                                        @foreach (['yes' => 'Yes', 'no' => 'No', 'abstain' => 'Abstain'] as $value => $text)
                                            <label class="x-check" for="a-{{ $vote->id }}-{{ $value }}"><input type="radio" id="a-{{ $vote->id }}-{{ $value }}" name="ballot_answer" value="{{ $value }}" required><span>{{ $text }}</span></label>
                                        @endforeach
                                    </fieldset>
                                    <div class="x-row">
                                        <button class="btn btn-primary" type="submit">Cast my vote</button>
                                    </div>
                                @endif
                                {{-- The last field on purpose: it proves that the whole form arrived, and the script fills it up so that every ballot has the same length. --}}
                                <input type="hidden" name="ballot_end" value="{{ \App\Http\Controllers\MemberBallotController::END }}">
                            </form>
                        @elseif ($reason === \App\Assembly\Eligibility::VOTED)
                            <p style="margin:0">{{ $reason }} Your vote is counted.</p>
                        @elseif ($reason === \App\Assembly\Eligibility::NOT_ORDINARY && $me->membership_kind === \App\Members\MembershipKind::Extraordinary && $me->membership_end_requested_at === null)
                            <p style="margin:0">{{ $reason }} You may speak.</p>
                        @else
                            <p style="margin:0">{{ $reason }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        @if ($record !== null)
            <div class="x-stack" id="record">
                <h2 class="x-h2">Record of the assembly</h2>
                @include('assembly._record')
                <div class="x-card x-stack" style="gap:.5rem" id="minutes">
                    @if ($hasMinutes)
                        <p style="margin:0"><a class="btn btn-primary" href="{{ route('members.assemblies.minutes', $assembly->id) }}">Download the signed minutes</a></p>
                    @else
                        <p style="margin:0">The signed minutes follow.</p>
                    @endif
                </div>
            </div>
        @elseif ($results->isNotEmpty())
            <div class="x-stack" id="results">
                <h2 class="x-h2">Results</h2>
                @foreach ($results as $result)
                    @include('assembly._result', ['vote' => $result, 'candidates' => $result->candidates])
                @endforeach
            </div>
        @endif

        @if ($assembly->status !== \App\Models\Assembly::ENDED)
            <div class="x-card">
                <h2 class="x-card-h">Your membership</h2>
                <p style="margin:0">
                    @if ($me->membership_end_requested_at !== null)
                        You left ERN on {{ $me->membership_end_requested_at->copy()->setTimezone($assembly->timezone ?: 'Europe/Berlin')->format('j F Y') }}. You do not vote at the assembly.
                    @elseif ($me->membership_kind === \App\Members\MembershipKind::Ordinary)
                        Your membership: Ordinary member, you may vote.
                    @elseif ($me->membership_kind === \App\Members\MembershipKind::Extraordinary)
                        Extraordinary member: you may attend and speak. Only ordinary members vote (statutes § 15).
                    @else
                        Your kind of membership is not set yet. Write to board@esportsresearch.net before the assembly.
                    @endif
                </p>
            </div>
        @endif
    </div>
@endsection
