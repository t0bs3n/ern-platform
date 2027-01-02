{{-- The head of a teaching unit, on the student page and on the teacher guide: where you are, how far the unit is, its title. --}}
<nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('teaching.index') }}">Teaching library</a></li><li aria-current="page">Teaching unit</li></ol></nav>
<div class="x-item-tags" style="margin-bottom:.5rem">
    @if ($unit->status === \App\Models\TeachingUnit::READY)
        <span class="x-tag"><x-icon name="check" />Teaching unit ready</span>
    @else
        <span class="x-tag x-grey">Recording available, unit in preparation</span>
    @endif
    <span class="x-tag x-grey">{{ $unit->topic }}</span>
    <span class="x-tag x-grey">{{ $unit->level }}</span>
</div>
<h1>{{ $unit->title }}</h1>
