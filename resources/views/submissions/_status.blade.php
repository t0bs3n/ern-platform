{{-- The status of a submitted abstract (R5-05): the card and the timeline. $authorStatus is one of AuthorStatus::LABELS' keys, worked out
     from `submissions.status` only. $feedback is the editor's text of the newest SENT decision (R5-11), shown in paragraphs. Nothing here
     reads a review, a reviewer or an unsent decision. R5-12: "Revise the abstract" while $revisionOpen (a POST with `do=revise` to the address of the page, no `action`), else the sentence that the date has
     passed. $revisionDue is the day of SubmissionRevision::dueOn(); R5-16 passes both when it includes this on the member's page. --}}
@php
    $due = $revisionDue ?? $conference->revisions_due_on;
    $open = $revisionOpen ?? null;
    $icon = ['review' => 'clock', 'revised' => 'clock', 'revise' => 'pen', 'rejected' => 'x', 'accepted' => 'check'][$authorStatus];
    $headline = \App\Conference\AuthorStatus::label($authorStatus);
    $sentence = match ($authorStatus) {
        'review' => 'The Scientific Committee is reading your abstract. You do not need to do anything.',
        'revise' => 'Your abstract is accepted if you make the changes below.'.($due ? ' The revised abstract is due on '.$due->format('j F Y').'.' : ''),
        'revised' => 'Thank you. The editor checks the revised abstract. You hear from us by e-mail.',
        'accepted' => 'Congratulations. Your abstract is part of the '.$conference->name.' program.',
        'rejected' => 'We are sorry. Your abstract could not be accepted this time.',
    };
    $decisionLine = $authorStatus === 'review'
        ? ($conference->decisions_on ? 'On '.$conference->decisions_on->format('j F Y').', by e-mail and on this page' : 'By e-mail and on this page')
        : $headline;
@endphp
<div class="x-stack">
    <div class="x-card">
        <span class="x-item-meta">Reference number {{ $submission->reference }} · {{ \App\Conference\SubmissionWindow::FORMATS[(string) $submission->format] ?? '' }} · {{ $submission->strand }}</span>
        <h2 style="font-size:1.375rem;margin:.25rem 0 1rem">{{ $submission->title }}</h2>
        <div class="x-notice" style="padding:0" role="status"><x-icon :name="$icon" /><div><strong>{{ $headline }}</strong><p class="x-small" style="margin:.125rem 0 0">{{ $sentence }}</p></div></div>
        @if (filled($feedback) && in_array($authorStatus, ['revise', 'rejected', 'accepted'], true))
            <h3 style="font-size:1.0625rem;margin:1.25rem 0 .375rem">Feedback from the editor</h3>
            <div class="x-cite" style="user-select:text">
                @foreach (preg_split('/\R\s*\R/u', trim((string) $feedback)) as $paragraph)
                    <p style="margin:{{ $loop->first ? '0' : '.5rem' }} 0 0">@foreach (preg_split('/\R/u', $paragraph) as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
                @endforeach
            </div>
        @endif
        @if ($authorStatus === 'revise')
            @if ($open === true)
                <form method="POST" class="x-row" style="margin-top:1rem" novalidate>
                    @csrf
                    <button class="btn btn-primary" type="submit" name="do" value="revise">Revise the abstract</button>
                </form>
            @elseif ($open === false)
                <p class="x-small" style="margin:1rem 0 0">The date for the revision has passed. Please write to {{ config('ern.conference_email') }} and name your reference number.</p>
            @endif
        @endif
        @if ($registerLink)
            <div class="x-row" style="margin-top:1rem"><a href="{{ route('conferences.show', [$conference, 'registration']) }}" class="btn btn-primary x-btn-sm">How to register</a></div>
        @endif
    </div>
    <ol class="x-timeline">
        <li><strong>Submitted</strong><span>Confirmation sent to {{ $submission->email }}</span></li>
        <li class="{{ $authorStatus === 'review' ? 'x-wait' : '' }}"><strong>Review by the Scientific Committee</strong><span>One or two reviewers, then the final editor</span></li>
        <li class="{{ $authorStatus === 'review' ? 'x-todo' : (in_array($authorStatus, ['revise', 'revised'], true) ? 'x-wait' : '') }}"><strong>Decision</strong><span>{{ $decisionLine }}</span></li>
        <li class="{{ $authorStatus === 'accepted' ? 'x-wait' : 'x-todo' }}"><strong>Registration</strong><span>{{ $conference->register_by_on ? 'At least one author registers by '.$conference->register_by_on->format('j F Y') : 'At least one author registers for the conference' }}</span></li>
    </ol>
</div>
