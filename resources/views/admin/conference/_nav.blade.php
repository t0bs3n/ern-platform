{{-- The parts of one conference in the Conference tab (R4-04). The Book of Abstracts (R4-19) and the author claims (R4-35) join here; Sponsors have their own pages.
     The submissions (R5-07) are for `see-submissions`: a final editor sees that chip only, because the others answer 403 for them. --}}
@php
    $submissionCount = $conference->submissions()->where('status', '!=', \App\Models\Submission::DRAFT)->count();
@endphp
<nav class="x-chips" aria-label="Conference {{ $conference->name }}">
    @can('manage-conference')
        <a class="x-chip" href="{{ route('admin.conference.edit', $conference) }}"@if ($part === 'details') aria-current="page"@endif>Details</a>
        <a class="x-chip" href="{{ route('admin.conference.abstracts.index', $conference) }}"@if ($part === 'abstracts') aria-current="page"@endif>Abstracts ({{ $conference->abstracts()->count() }})</a>
        <a class="x-chip" href="{{ route('admin.conference.program.index', $conference) }}"@if ($part === 'program') aria-current="page"@endif>Program</a>
        <a class="x-chip" href="{{ route('admin.conference.book.edit', $conference) }}"@if ($part === 'book') aria-current="page"@endif>Book</a>
        <a class="x-chip" href="{{ route('admin.conference.claims.index', $conference) }}"@if ($part === 'claims') aria-current="page"@endif>Author claims ({{ \App\Conference\AuthorClaims::openCount($conference) }})</a>
    @endcan
    @can('see-submissions')
        @if ($conference->submissions_on_platform || $submissionCount > 0 || $part === 'submissions')
            <a class="x-chip" href="{{ route('admin.conference.submissions.index', $conference) }}"@if ($part === 'submissions') aria-current="page"@endif>Submissions ({{ $submissionCount }})</a>
        @endif
    @endcan
</nav>
