@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Proposal | Teaching | Admin area'])

@php
    use App\Models\LectureProposal;
    use App\Teaching\ProposalStatus;
    use App\Teaching\ProposalWorkflow;

    $step = (int) $proposal->step;
    $outcome = ProposalStatus::outcome($proposal);
    $facts = [
        'Format and length' => $proposal->format,
        'What should students be able to do afterwards?' => $proposal->outcomes,
        'E-mail address' => $proposal->email,
        'Your expertise on the topic' => $proposal->expertise,
        'Your time zone' => $proposal->timezone_note,
        'Materials you can contribute' => $proposal->materials_offer,
        'Support you would like from ERN' => $proposal->support_wish,
    ];
    $sent = $proposal->created_at?->copy()->timezone('Europe/Oslo')->format('j F Y');
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'proposals'])
    <div class="x-card x-stack" style="gap:1.25rem">
        <div class="x-row x-between">
            <div>
                <span class="x-item-meta">Proposal by {{ $proposal->name }}{{ $proposal->user_id === null ? ', not a member' : '' }} · {{ $proposal->level }}@if (filled($proposal->availability)) · available: {{ $proposal->availability }}@endif</span>
                <h2 class="x-card-h" style="margin:.125rem 0 0">{{ $proposal->title }}</h2>
            </div>
            <a class="x-link" href="{{ route('admin.teaching.proposals') }}">Back to the proposals</a>
        </div>
        <p class="x-small" style="margin:0;white-space:pre-line">{{ $proposal->description }}</p>
        <dl class="x-facts x-small">
            @foreach ($facts as $label => $value)
                @if (filled($value))
                    <div><dt>{{ $label }}</dt><dd style="white-space:pre-line">{{ $value }}</dd></div>
                @endif
            @endforeach
            <div><dt>Sent on {{ $sent }}</dt><dd>{{ $proposal->series ? 'Autumn series '.$proposal->series->year : 'No call' }}</dd></div>
        </dl>

        @if ($outcome !== null)
            <div class="x-notice" style="padding:0" role="status">
                <x-icon :name="$outcome === 'needs_changes' ? 'pen' : 'x'" />
                <div>
                    <strong>Outcome: {{ ProposalStatus::OUTCOME_LABELS[$outcome] }}</strong>
                    <p class="x-small" style="margin:.125rem 0 .5rem">What the speaker reads: {{ ProposalStatus::OUTCOME_MESSAGES[$outcome] }}</p>
                    <form method="POST" action="{{ route('admin.teaching.proposals.reopen', $proposal) }}">
                        @csrf
                        @include('admin.teaching._stamp')
                        <button class="x-link" type="submit">Reopen the proposal</button>
                    </form>
                </div>
            </div>
        @else
            <ol class="x-wf" aria-label="Progress">
                @foreach (LectureProposal::STEPS as $n => $label)
                    <li class="{{ $n < $step ? 'x-done' : ($n === $step ? 'x-now' : '') }}"@if ($n === $step) aria-current="step"@endif><span>{{ $n + 1 }}</span>{{ $label }}</li>
                @endforeach
            </ol>
            <div>
                <h3 class="x-h4" style="margin-top:0">To do at this step</h3>
                <ul class="x-small">
                    @foreach (ProposalWorkflow::todo($step) as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
                <div class="x-row" style="margin-top:.75rem">
                    @if ($step < 7)
                        <form method="POST" action="{{ route('admin.teaching.proposals.next', $proposal) }}">
                            @csrf
                            @include('admin.teaching._stamp')
                            <button class="btn btn-primary x-btn-sm" type="submit">Move to: {{ LectureProposal::STEPS[$step + 1] }}</button>
                        </form>
                    @else
                        <span class="x-tag"><x-icon name="check" />Published in the Teaching library</span>
                    @endif
                    @if ($step > 0)
                        <form method="POST" action="{{ route('admin.teaching.proposals.back', $proposal) }}">
                            @csrf
                            @include('admin.teaching._stamp')
                            <button class="x-link" type="submit">One step back</button>
                        </form>
                    @endif
                </div>
                <form method="POST" action="{{ route('admin.teaching.proposals.outcome', $proposal) }}">
                    @csrf
                    @include('admin.teaching._stamp')
                    <p class="x-small" style="margin:1rem 0 .375rem;font-weight:600">Or another outcome</p>
                    <div class="x-chips">
                        @foreach ($allowed as $key)
                            <button class="x-chip" type="submit" name="outcome" value="{{ $key }}">{{ ProposalStatus::OUTCOME_LABELS[$key] }}</button>
                        @endforeach
                    </div>
                    <p class="x-small x-muted" style="margin:.5rem 0 0">Write the feedback first. The speaker sees the outcome and the feedback together.</p>
                </form>
            </div>
        @endif

        <form class="x-stack" style="gap:.75rem;max-width:30rem" method="POST" novalidate action="{{ route('admin.teaching.proposals.owner', $proposal) }}">
            @csrf
            @method('PUT')
            @if ($ownerGone)
                <p class="x-small" style="margin:0">{{ $ownerName }} is no longer on the lecture team. Choose another owner.</p>
            @endif
            <x-select name="owner_id" label="ERN owner" placeholder="Nobody yet" :options="$owners" :value="old('owner_id', $ownerGone ? null : $proposal->owner_id)" />
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Save the owner</button></div>
        </form>

        <form class="x-stack" style="gap:.75rem;max-width:30rem" method="POST" novalidate action="{{ route('admin.teaching.proposals.notes', $proposal) }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="notes_hash" value="{{ $notesHash }}">
            <x-textarea name="internal_notes" label="Internal notes" rows="3" placeholder="Only the lecture team sees this." help="Never sent to the speaker." :value="old('internal_notes', $proposal->internal_notes)" />
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Save the notes</button></div>
        </form>
    </div>
@endsection
