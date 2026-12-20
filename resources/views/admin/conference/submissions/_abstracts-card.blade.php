{{-- R5-14. The card "Book of Abstracts" on the list page, only for the conference team and admins. $abstractsCard is the number of accepted
     submissions without an abstract draft (never the person's own). The button is a link to the confirmation page: nothing is made from here. --}}
@if ($abstractsCard !== null)
    <div class="x-card x-stack" style="gap:.5rem">
        <h3 class="x-h4" style="margin:0">Book of Abstracts</h3>
        <p class="x-small x-muted" style="margin:0">Abstract drafts are made from the accepted submissions. You check and publish them under Abstracts.</p>
        <p class="x-small" style="margin:0">{{ $abstractsCard }} accepted {{ $abstractsCard === 1 ? 'submission has' : 'submissions have' }} no abstract draft yet.</p>
        <div class="x-row"><a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.submissions.abstracts', $conference) }}">Create abstract drafts from the accepted submissions</a></div>
    </div>
@endif
