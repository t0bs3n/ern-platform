{{-- The parts of the Teaching tab (R3-02, R3-11). Proposals (R3-17) joins here. --}}
<nav class="x-chips" aria-label="Teaching tab">
    <a class="x-chip" href="{{ route('admin.teaching.program') }}"@if ($part === 'program') aria-current="page"@endif>Autumn program</a>
    <a class="x-chip" href="{{ route('admin.teaching.library') }}"@if ($part === 'library') aria-current="page"@endif>Teaching library</a>
</nav>
