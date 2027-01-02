@php
    $isNew = $vote === null;
    $election = $kind === \App\Models\AssemblyVote::ELECTION;
    $draft = $isNew || $vote->isDraft();
    $inSession = $assembly->isOpen();
    $topic = $isNew ? null : \App\Assembly\VoteTopic::tryFrom((string) $vote->topic);
    $chosenTopic = old('topic', $vote?->topic ?? \App\Assembly\VoteTopic::General->value);
    $chosenTopic = \App\Assembly\VoteTopic::tryFrom(is_string($chosenTopic) ? $chosenTopic : '') ?? \App\Assembly\VoteTopic::General;
    $action = $isNew ? route('admin.assembly.votes.store', [$assembly, 'kind' => $kind]) : route('admin.assembly.votes.update', [$assembly, $vote]);
    $searchAction = $isNew ? '' : route('admin.assembly.votes.edit', [$assembly, $vote]);
    $heading = $isNew ? ($election ? 'Add an election' : 'Add a question') : $vote->title;
    $nextPlace = $election && ! $isNew && $vote->places !== null ? (int) $vote->places : null;
@endphp
@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => $heading.' | Admin area'])

@section('panel')
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <div class="x-row x-between">
            <div>
                <span class="x-item-meta">{{ $assembly->title.($isNew ? '' : ', '.$vote->kindLabel().', '.$vote->statusLabel()) }}</span>
                <h2 class="x-card-h" style="margin:.125rem 0 0">{{ $heading }}</h2>
            </div>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        </div>

        @if (session('status'))
            <div class="x-card" role="status" data-follow-jump><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
        @endif
        @if ($errors->has('vote'))
            <div class="x-card" role="alert"><p class="x-small" style="margin:0">{{ $errors->first('vote') }}</p></div>
        @endif

        @if (! $isNew && ! $draft)
            <div class="x-card x-stack" style="gap:.5rem">
                @if ($election)
                    <p class="x-small" style="margin:0">Office: {{ $vote->title }}. Places to fill: {{ (int) $vote->places }}.</p>
                @elseif ($vote->isUnopposed())
                    <p class="x-small" style="margin:0">Office: {{ $vote->title }}. Candidate: {{ $candidates->first()?->name }}. Held as a question with Yes, No and Abstain.</p>
                @else
                    <p class="x-small" style="margin:0">Topic: {{ $vote->topicLabel() }}.</p>
                @endif
                @if ($progress !== null)
                    {{-- Only these two numbers. Never a count per answer or candidate while the vote is open. --}}
                    <p style="margin:0" role="status"><strong>{{ $progress['voted'] }} of {{ $progress['entitled'] }} have voted</strong></p>
                @endif
            </div>
        @endif

        @if (! $isNew && $vote->hasResult())
            @include('assembly._result', ['vote' => $vote, 'candidates' => $candidates])
            @if ($apply !== null)
                @php
                    $applyZone = $assembly->timezone ?: \App\Models\Assembly::DEFAULT_TIMEZONE;
                    $applyName = $apply['subject']?->full_name;
                @endphp
                @if ($vote->applied_at !== null)
                    <div class="x-card"><p style="margin:0" role="status">Applied on {{ $vote->applied_at->setTimezone($applyZone)->format('j F Y') }}.</p></div>
                @elseif ($vote->status !== \App\Models\AssemblyVote::CONFIRMED)
                    <div class="x-card"><p class="x-small" style="margin:0">Confirm the result first, then the kind of membership can be changed here.</p></div>
                @elseif ($vote->passed === true)
                    <div class="x-card x-stack" style="gap:.5rem">
                        @if ($apply['refusal'] === null)
                            <form class="x-stack" style="gap:.5rem" method="POST" action="{{ route('admin.assembly.votes.apply', [$assembly, $vote]) }}">
                                @csrf
                                <div class="x-row"><button class="btn btn-primary" type="submit">Make {{ $applyName }} an ordinary member</button></div>
                                <p class="x-small x-muted" style="margin:0">Changes the kind of membership to Ordinary member. The member page and the log name this vote.</p>
                            </form>
                        @else
                            <p class="x-small" style="margin:0">{{ $apply['refusal'] }}</p>
                        @endif
                    </div>
                @endif
            @endif
            @if ($vote->electsPeople() && $candidates->contains(fn ($c) => $c->isElected()))
                <div class="x-card x-stack" style="gap:.75rem">
                    <h3 class="x-card-h" style="margin:0">Accepted the election</h3>
                    @foreach ($candidates->filter(fn ($c) => $c->isElected()) as $person)
                        <form class="x-row x-between" method="POST" action="{{ route('admin.assembly.votes.candidates.accepted', [$assembly, $vote, $person]) }}">
                            @csrf
                            <label class="x-check" for="accepted-{{ $person->id }}"><input type="checkbox" id="accepted-{{ $person->id }}" name="accepted" value="1" @checked($person->accepted_at !== null)><span>Accepted the election<span class="x-vh"> for {{ $person->name }}</span></span></label>
                            <span class="x-small">{{ $person->name }}@if ($person->accepted_at !== null). Accepted the election on {{ $person->accepted_at->setTimezone($assembly->timezone ?: 'Europe/Berlin')->format('j F Y') }}.@endif</span>
                            <button class="btn btn-outline x-btn-sm" type="submit">Save<span class="x-vh"> for {{ $person->name }}</span></button>
                        </form>
                    @endforeach
                </div>
            @endif
        @endif

        @if ($draft)
            @if (! $inSession && ! $isNew)
                <p class="x-small x-muted" style="margin:0">The vote can be opened when the assembly is in session.</p>
            @endif
            <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ $action }}">
                @csrf
                @if (! $isNew)
                    @method('PUT')
                    <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($vote, \App\Http\Controllers\Admin\AssemblyVoteController::FORM_COLUMNS) }}">
                @endif
                <input type="hidden" name="kind" value="{{ $kind }}">
                @if ($election)
                    <x-field name="title" label="Office" :value="old('title', $vote?->title)" mark="required" help="For example Board or Auditor." />
                    <x-field name="places" type="number" label="Places to fill" :value="old('places', $vote?->places ?? 1)" mark="required" min="1" max="9" help="Each voter has this many votes, at most one per candidate, and may give fewer." />
                    <x-select name="board_part" label="For the board" placeholder="Not for the board" :options="['whole' => 'The whole board', 'chair1' => '1st Chair', 'chair2' => '2nd Chair']" :value="old('board_part', $vote?->board_part)" help='Used by "Update the board list" after the assembly.' />
                @else
                    <x-field name="title" label="Wording" :value="old('title', $vote?->title)" mark="required" />
                    <fieldset class="x-fieldset">
                        <legend>Topic <span class="x-req" aria-hidden="true">*</span></legend>
                        @foreach ($topics as $option)
                            <label class="x-check" for="f-topic-{{ $option->value }}"><input type="radio" id="f-topic-{{ $option->value }}" name="topic" value="{{ $option->value }}" @checked($chosenTopic === $option) @if ($errors->has('topic')) aria-invalid="true" aria-describedby="f-topic-err" @endif><span>{{ $option->label() }}@if ($option->majority() === \App\Assembly\VoteTopic::THREE_QUARTERS)<br><small class="x-muted">Needs three quarters of the votes cast (statutes § 15).</small>@endif @if ($option->leavesOutBoard())<br><small class="x-muted">Board members linked to an account are left out by themselves when the vote opens.</small>@endif</span></label>
                        @endforeach
                        @if ($errors->has('topic'))
                            @php \App\Support\FormErrorTargets::mark('f-topic-general'); @endphp
                            <span class="x-err" id="f-topic-err">{{ $errors->first('topic') }}</span>
                        @endif
                        <small class="x-muted">A change of purpose needs the consent of all members in writing (statutes § 15). The platform cannot record it.</small>
                    </fieldset>
                @endif
                <div class="x-row">
                    <button class="btn btn-primary" type="submit">Save the vote</button>
                </div>
            </form>
        @endif

        @if ($noWholeBoard)
            <div class="x-card" role="status" data-follow-jump><p class="x-small" style="margin:0">No election of the whole board of this assembly is confirmed yet. The 1st and the 2nd Chair are elected from those elected to the board.</p></div>
        @elseif (count($notOnBoard) > 0)
            <div class="x-card" role="status" data-follow-jump><p class="x-small" style="margin:0">Not elected to the board in this assembly: {{ implode(', ', $notOnBoard) }}. A chair must be one of those elected to the board, or "Update the board list" refuses the result.</p></div>
        @endif

        @if (! $isNew && $draft && ! $election && $topic?->needsSubject())
            <section class="x-card x-stack" style="gap:1rem" aria-labelledby="subject-h">
                <h3 class="x-card-h" id="subject-h" style="margin:0">Member</h3>
                @if ($subject !== null)
                    <div class="x-row x-between">
                        <span>{{ $subject->full_name }}</span>
                        <form method="POST" action="{{ route('admin.assembly.votes.subject', [$assembly, $vote]) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="member" value="">
                            <button class="btn btn-outline x-btn-sm" type="submit">Remove</button>
                        </form>
                    </div>
                    <p class="x-small x-muted" style="margin:0">This member does not vote on this question.</p>
                @else
                    <p class="x-small" style="margin:0">Choose the member this vote is about.@if ($topic === \App\Assembly\VoteTopic::MakeOrdinary) Only an extraordinary member can be made ordinary.@endif</p>
                @endif
                @include('admin.assembly._vote-search', ['box' => 'subject', 'label' => 'Search for a member', 'button' => 'Choose', 'route' => route('admin.assembly.votes.subject', [$assembly, $vote]), 'method' => 'PUT'])
            </section>
        @endif

        {{-- Confirming and canceling delete the board rows, so the card shows only on a draft and while the vote is open or closed. --}}
        @if (! $isNew && ! $election && $topic?->leavesOutBoard() && ($draft || $vote->isOpen() || $vote->isClosed()))
            <section class="x-card x-stack" style="gap:.5rem" aria-labelledby="board-h">
                <h3 class="x-card-h" id="board-h" style="margin:0">Board members</h3>
                @if ($draft)
                    @if (count($boardOut) === 0 && count($boardUnlinked) === 0)
                        <p class="x-small" style="margin:0">No board member is listed on About Us.</p>
                    @endif
                    @if (count($boardOut) > 0)
                        <p class="x-small" style="margin:0">Left out by themselves when the vote opens: {{ implode(', ', $boardOut) }}.</p>
                    @endif
                    @if (count($boardUnlinked) > 0)
                        <p class="x-small" style="margin:0">Not linked to an account: {{ implode(', ', $boardUnlinked) }}. If one of them is a member, leave them out by hand below.</p>
                    @endif
                @else
                    <p class="x-small" style="margin:0">Left out as board members when the vote opened: {{ count($boardOut) > 0 ? implode(', ', $boardOut) : 'nobody' }}.</p>
                @endif
            </section>
        @endif

        @if (! $isNew && $draft && ! $election)
            <section class="x-card x-stack" style="gap:1rem" aria-labelledby="out-h">
                <h3 class="x-card-h" id="out-h" style="margin:0">Also leave out</h3>
                <p class="x-small x-muted" style="margin:0">Only when the board decided so.</p>
                @if ($leftOut->isNotEmpty())
                    <ul class="x-stack" style="gap:.5rem;margin:0;padding:0;list-style:none">
                        @foreach ($leftOut as $member)
                            <li class="x-row x-between">
                                <span>{{ $member->full_name }}</span>
                                <form method="POST" action="{{ route('admin.assembly.votes.left-out.remove', [$assembly, $vote, $member->id]) }}">
                                    @csrf
                                    <button class="btn btn-outline x-btn-sm" type="submit">Remove</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @include('admin.assembly._vote-search', ['box' => 'left-out', 'label' => 'Search for a member', 'button' => 'Leave out', 'route' => route('admin.assembly.votes.left-out.add', [$assembly, $vote]), 'method' => 'POST'])
            </section>
        @endif

        @if (! $isNew && $election)
            <section class="x-card x-stack" style="gap:1rem" aria-labelledby="cand-h">
                <h3 class="x-card-h" id="cand-h" style="margin:0">Candidates</h3>
                @if ($candidates->isEmpty())
                    <p class="x-small" style="margin:0">No candidate yet.</p>
                @else
                    <ul class="x-stack" style="gap:.5rem;margin:0;padding:0;list-style:none">
                        @foreach ($candidates as $candidate)
                            <li class="x-row x-between">
                                <span>{{ $candidate->name }}</span>
                                @if ($draft)
                                    <form method="POST" action="{{ route('admin.assembly.votes.candidates.remove', [$assembly, $vote, $candidate]) }}">
                                        @csrf
                                        <button class="btn btn-outline x-btn-sm" type="submit">Remove</button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($draft && $candidates->count() === 1 && $nextPlace === 1)
                    <p class="x-small" style="margin:0">One candidate for one place: members will be asked "Do you elect {{ $candidates->first()->name }} as {{ $vote->title }}?" and answer Yes, No or Abstain. {{ $candidates->first()->name }} is elected when more than half of the votes cast are Yes.</p>
                @endif
                @if ($draft)
                    <h4 class="x-small" style="margin:0"><strong>Add a candidate</strong></h4>
                    <p class="x-small x-muted" style="margin:0">Only ordinary members can be elected to the board (statutes § 9).</p>
                    @include('admin.assembly._vote-search', ['box' => 'candidate', 'label' => 'Search for a member', 'button' => 'Add a candidate', 'route' => route('admin.assembly.votes.candidates.add', [$assembly, $vote]), 'method' => 'POST'])
                @endif
            </section>
        @endif

        @if (! $isNew && ! $election && ! $draft && $subject !== null)
            <p class="x-small" style="margin:0">Member: {{ $subject->full_name }}. This member does not vote on this question.</p>
        @endif

        @if (! $isNew && ($entitledNow !== null || ($inSession && in_array($vote->status, [\App\Models\AssemblyVote::DRAFT, \App\Models\AssemblyVote::OPEN, \App\Models\AssemblyVote::CLOSED], true))))
            <div class="x-card x-stack" style="gap:.75rem">
                @if ($entitledNow !== null)
                    <p class="x-small" style="margin:0">Members entitled to vote now: {{ $entitledNow }}.</p>
                @endif
                @if ($vote->isDraft() && $inSession)
                    <form method="POST" action="{{ route('admin.assembly.votes.open', [$assembly, $vote]) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">Open the vote</button>
                    </form>
                @endif
                @if ($vote->isOpen() && $inSession)
                    <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.assembly.votes.edit', [$assembly, $vote]) }}">Reload</a></p>
                    <form method="POST" action="{{ route('admin.assembly.votes.close', [$assembly, $vote]) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">Close the vote</button>
                    </form>
                @endif
                @if ($vote->isClosed() && $inSession)
                    <div class="x-row"><a class="btn btn-primary" href="{{ route('admin.assembly.votes.confirm', [$assembly, $vote]) }}">Confirm the result</a></div>
                @endif
                @if (in_array($vote->status, [\App\Models\AssemblyVote::DRAFT, \App\Models\AssemblyVote::OPEN], true) && $inSession)
                    <div class="x-row"><a class="btn btn-outline" href="{{ route('admin.assembly.votes.cancel', [$assembly, $vote]) }}">Cancel the vote</a></div>
                @endif
            </div>
        @endif
    </div>
@endsection
