{{-- R5-10, R5-11 ("Send to the author", the stored due date in the box of a sent decision). Section "2. Final decision by the editor". The team sees the saved decision and the preview of the e-mail, read only; the
     forms and buttons show only where the policy allows them (hiding them is not the check: every route checks again). The feedback and
     the names go only through {{ }}. The preview is the same partial as the e-mail itself, without the private link. --}}
@php
    $canDecide = auth()->user()->can('decide', $submission);
    $sent = $decision?->sent_at !== null;
    $saver = $decision?->decidedBy?->full_name;
@endphp
<h3 class="x-h4" id="decision" style="margin-top:0">2. Final decision by the editor</h3>

@if ($forAdmins)
    <p>Decided by an admin.</p>
@endif
@if ($submission->editor_conflict)
    @can('clearEditorConflict', $submission)
        <form method="post" action="{{ route('admin.conference.submissions.editor-conflict.destroy', [$conference, $submission]) }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-outline x-btn-sm" type="submit">Let the final editor decide again</button>
        </form>
    @endcan
@endif

@if ($decision !== null)
    <p class="x-small" style="margin-bottom:.5rem"><strong>Decision: {{ \App\Models\SubmissionDecision::RESULTS[$decision->result] ?? '' }}</strong> · {{ $sent ? 'sent on '.$sentOn : ($waiting ? 'waiting to be sent' : ($decision->mayHaveArrived() ? 'not marked as sent' : 'saved, not sent yet')) }}</p>
    @if ($decision->mayHaveArrived())
        <p class="x-small" style="margin:0 0 .5rem"><strong>The author may have it already.</strong> The e-mail is on its way, or the mail server did not confirm it. If this page still says so in a minute, the link in that e-mail does not work. Ask the author before you send the decision again or change it.</p>
    @endif
    @if ($savedOn !== null)
        <p class="x-small x-muted" style="margin:0 0 .5rem">Saved{{ $saver !== null ? ' by '.$saver : '' }} on {{ $savedOn }} ({{ $conference->time_label }})</p>
    @endif
    <p class="x-small" style="margin:0 0 .25rem"><strong>Feedback for the authors</strong></p>
    @if (filled($decision->feedback))
        @foreach ($paragraphs((string) $decision->feedback) as $lines)
            <p class="x-small" style="margin:.25rem 0 0">@foreach ($lines as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
        @endforeach
    @else
        <p class="x-small" style="margin:0">No feedback.</p>
    @endif

    <div class="x-mail" style="margin-top:.75rem">
        <p class="x-small x-muted" style="margin:0 0 .375rem">{{ $sent ? 'What the author received' : 'Preview of the e-mail to the author' }}</p>
        <p class="x-small" style="margin:0"><strong>To:</strong> {{ $submission->author_name }}, corresponding author<br><strong>Subject:</strong> {{ $preview['subject'] }}</p>
        <div class="x-small x-stack" style="gap:.5rem;margin-top:.5rem">
            @include('mail._submission-decided-body', ['conference' => $preview['conference'], 'reference' => $preview['reference'], 'result' => $preview['result'], 'due' => $preview['due'], 'hasFeedback' => $preview['hasFeedback'], 'link' => null])
        </div>
    </div>

    @if (! $sent && $canDecide)
        <div class="x-row" style="margin-top:.75rem">
            <form method="post" action="{{ route('admin.conference.submissions.decision.send', [$conference, $submission]) }}">
                @csrf
                <input type="hidden" name="decision" value="{{ $decision->id }}">
                @if ($decision->mayHaveArrived())<input type="hidden" name="knows" value="{{ $decision->send_failures }}">@endif
                <button class="btn btn-primary x-btn-sm" type="submit">Send to the author</button>
            </form>
            <form method="post" action="{{ route('admin.conference.submissions.decision.destroy', [$conference, $submission]) }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="decision" value="{{ $decision->id }}">
                @if ($decision->mayHaveArrived())<input type="hidden" name="knows" value="{{ $decision->send_failures }}">@endif
                <button class="x-link" type="submit">Change the decision</button>
            </form>
        </div>
    @endif
@elseif ($round === null)
    <p>Not decided.</p>
@elseif ($round === 1 && $finishedReviews === 0)
    <p>Not decided.</p>
    <p class="x-small x-muted">{{ $finishedReviews }} of {{ $placesTaken }} assigned reviews are finished. The decision can be saved once at least one review is finished.</p>
@elseif ($canDecide)
    @if ($round === 1)
        <p class="x-small x-muted" style="margin:0 0 .5rem">{{ $finishedReviews }} of {{ $placesTaken }} assigned reviews are finished.</p>
    @endif
    <form method="post" action="{{ route('admin.conference.submissions.decision.update', [$conference, $submission]) }}" class="x-stack" style="gap:.875rem" novalidate>
        @csrf
        @method('PUT')
        <x-textarea name="feedback" label="Feedback for the authors" rows="8" :value="old('feedback')" help="The authors receive this text with the decision. Notes of the reviewers stay internal unless you take them over." />
        <x-select name="result" label="Final decision" mark="required" :options="$results" :value="old('result')" placeholder="Choose" />
        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit" name="do" value="save">Save the decision</button>
            <button class="btn btn-outline x-btn-sm" type="submit" name="do" value="take">Take over the reviewer comments</button>
        </div>
        <p class="x-small x-muted" style="margin:0">Saving does not send anything. You see the e-mail first.</p>
    </form>
    @can('declareEditorConflict', $submission)
        <details class="x-details" style="margin-top:.75rem">
            <summary>I cannot decide this: conflict of interest</summary>
            <form method="post" action="{{ route('admin.conference.submissions.editor-conflict.store', [$conference, $submission]) }}" class="x-stack" style="gap:.5rem;margin-top:.5rem">
                @csrf
                <p class="x-small" style="margin:0">An admin decides this submission instead. You no longer see it, also not its reviews or the decision. You are not asked for a reason.</p>
                <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Hand this decision to an admin</button></div>
            </form>
        </details>
    @endcan
@elseif (! $forAdmins)
    <p>Not decided.</p>
@endif
