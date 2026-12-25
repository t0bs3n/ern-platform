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
    $zone = (string) ($proposal->series?->timezone ?: 'Europe/Oslo');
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
        @if (session('mail_failed'))
            <div class="x-notice" style="padding:0" role="alert"><x-icon name="x" /><div><strong>The e-mail could not be sent.</strong></div></div>
        @endif
        <p class="x-small" style="margin:0;white-space:pre-line">{{ $proposal->description }}</p>
        <dl class="x-facts x-small">
            @foreach ($facts as $label => $value)
                @if (filled($value))
                    <div><dt>{{ $label }}</dt><dd style="white-space:pre-line">{{ $value }}</dd></div>
                @endif
            @endforeach
            <div><dt>{{ $proposal->source === LectureProposal::SOURCE_MANUAL ? 'Added by hand on' : 'Sent on' }} {{ $sent }}</dt><dd>{{ $proposal->series ? 'Autumn series '.$proposal->series->year : 'No call' }}</dd></div>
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
                @if ($step >= 3)
                    @include('admin.teaching._date')
                @endif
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
                    <p class="x-small x-muted" style="margin:.25rem 0 0">Moving to Selected and every outcome except Withdrawn send the speaker an e-mail.</p>
                </form>
            </div>
        @endif

        @if ($step >= 3 || \App\Teaching\SpeakerMaterials::hasAnything($proposal))
            @include('admin.teaching._proposal-materials')
        @endif

        <form class="x-stack" style="gap:.75rem;max-width:30rem" method="POST" novalidate action="{{ route('admin.teaching.proposals.feedback', $proposal) }}">
            @csrf
            <x-textarea name="feedback" label="Feedback to the speaker" rows="3" maxlength="3000" help="The speaker gets an e-mail that there is news. The text is read in “My lectures”, never sent by e-mail." :value="old('feedback')" />
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Send the feedback</button></div>
        </form>
        @if ($proposal->feedback->isNotEmpty())
            <div>
                <h3 class="x-h4" style="margin-top:0">Sent to the speaker</h3>
                @foreach ($proposal->feedback as $row)
                    <p class="x-small" style="margin:0 0 .5rem;white-space:pre-line"><span class="x-muted">{{ $row->created_at->copy()->setTimezone($zone)->format('j F Y') }}:</span> {{ $row->body }}</p>
                @endforeach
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
        <div class="x-stack" style="gap:.75rem;max-width:30rem">
            <h3 class="x-h4" style="margin:0">Private link and contact details</h3>
            <form method="POST" action="{{ route('admin.teaching.proposals.link', $proposal) }}">
                @csrf
                <p class="x-small x-muted" style="margin:0 0 .5rem">The old link stops working and the speaker gets the new one by e-mail.</p>
                <button class="btn btn-outline x-btn-sm" type="submit">Make a new private link</button>
            </form>
            <form class="x-stack" style="gap:.75rem" method="POST" novalidate action="{{ route('admin.teaching.proposals.contact', $proposal) }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="contact_hash" value="{{ $contactHash }}">
                <label class="x-field" for="f-name">
                    <span>Speaker’s name</span>
                    <input class="x-input" id="f-name" name="name" type="text" maxlength="150"@if ($errors->has('name')) aria-invalid="true" aria-describedby="f-name-err"@endif @if ($errors->has('name')) autofocus @endif value="{{ is_scalar(old('name')) ? old('name') : $proposal->name }}">
                    @if ($errors->has('name'))<span class="x-err" id="f-name-err">{{ $errors->first('name') }}</span>@endif
                </label>
                <label class="x-field" for="f-email">
                    <span>E-mail address</span>
                    <input class="x-input" id="f-email" name="email" type="email" maxlength="255"@if ($errors->has('email')) aria-invalid="true" aria-describedby="f-email-err"@endif @if ($errors->has('email')) autofocus @endif value="{{ is_scalar(old('email')) ? old('email') : $proposal->email }}">
                    <small id="f-email-help">A new address gets a new private link. The old address gets a notice.</small>
                    @if ($errors->has('email'))<span class="x-err" id="f-email-err">{{ $errors->first('email') }}</span>@endif
                </label>
                <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Change name or e-mail address</button></div>
            </form>
            @if ($canDelete)
                <p style="margin:0"><a class="x-link" href="{{ route('admin.teaching.proposals.delete', $proposal) }}">Delete this proposal</a></p>
            @endif
        </div>
    </div>
@endsection
