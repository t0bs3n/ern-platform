{{-- The parts of the Teaching tab (R3-02, R3-11). Proposals (R3-17) come first. --}}
<nav class="x-chips" aria-label="Teaching tab">
    <a class="x-chip" href="{{ route('admin.teaching.proposals') }}"@if ($part === 'proposals') aria-current="page"@endif>Proposals ({{ \App\Teaching\ProposalQueue::totalCount() }})</a>
    <a class="x-chip" href="{{ route('admin.teaching.program') }}"@if ($part === 'program') aria-current="page"@endif>Autumn program{{ \App\Teaching\TeachingAttention::seriesToPublish(now()) !== null ? ' · draft to publish' : '' }}</a>
    <a class="x-chip" href="{{ route('admin.teaching.library') }}"@if ($part === 'library') aria-current="page"@endif>Teaching library</a>
</nav>
