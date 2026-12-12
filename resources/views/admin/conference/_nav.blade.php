{{-- The parts of one conference in the Conference tab (R4-04). Sponsors and Book join with their tasks. --}}
<nav class="x-chips" aria-label="Conference {{ $conference->name }}">
    <a class="x-chip" href="{{ route('admin.conference.edit', $conference) }}"@if ($part === 'details') aria-current="page"@endif>Details</a>
    <a class="x-chip" href="{{ route('admin.conference.abstracts.index', $conference) }}"@if ($part === 'abstracts') aria-current="page"@endif>Abstracts ({{ $conference->abstracts()->count() }})</a>
    <a class="x-chip" href="{{ route('admin.conference.program.index', $conference) }}"@if ($part === 'program') aria-current="page"@endif>Program</a>
</nav>
