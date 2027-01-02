{{-- R5-14. The card "Book of Abstracts" on the list page, only for the conference team and admins. $abstractsCard is the number of accepted
     submissions without an abstract draft (never the person's own). The button is a link to the confirmation page: nothing is made from here. --}}
@if ($abstractsCard !== null)
    <div class="x-card x-stack" style="gap:.5rem">
        <h3 class="x-h4" style="margin:0">Book of Abstracts</h3>
        <p class="x-small x-muted" style="margin:0">Abstract drafts are made from the accepted submissions. You check and publish them under Abstracts.</p>
        <p class="x-small" style="margin:0">{{ $abstractsCard }} accepted {{ $abstractsCard === 1 ? 'submission has' : 'submissions have' }} no abstract draft yet.</p>
        @if ($ownWaiting > 0)
            <p class="x-small" style="margin:0">{{ $ownWaiting === 1 ? 'Your own accepted submission is' : 'Your own accepted submissions are' }} not counted here. Ask another member of the conference team to create the draft.</p>
        @endif
        <div class="x-row"><a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.submissions.abstracts', $conference) }}">Create abstract drafts from the accepted submissions</a></div>
        {{-- R5-15. The download: what is in it and what is not. --}}
        @if ($export['file'] > 0)
            <p class="x-small" style="margin:.5rem 0 0">The file for the Book of Abstracts holds {{ $export['file'] }} accepted {{ $export['file'] === 1 ? 'abstract' : 'abstracts' }}, with the text as the authors sent it. Corrections made under Abstracts are not in it.</p>
        @endif
        @if ($export['own'] > 0)
            <p class="x-small" style="margin:0">{{ $export['own'] === 1 ? 'Your own accepted submission is' : 'Your own accepted submissions are' }} not in your file. Ask another member of the conference team to download it.</p>
        @endif
        @if ($export['down'] > 0)
            <p class="x-small" style="margin:0">{{ $export['down'] }} left out: the abstract is hidden or was deleted under Abstracts.</p>
        @endif
        @if ($export['file'] > 0)
            <div class="x-row"><a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.submissions.export', $conference) }}">Download the accepted abstracts (CSV)</a></div>
            <p class="x-small x-muted" style="margin:0">The file holds names and institutions. Delete your copy when the book is done.</p>
        @endif
    </div>
@endif
