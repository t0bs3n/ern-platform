{{-- Parts 1 and 3 of the proposal form (R3-14 and R3-15): the proposal page and the speaker's revision use the same fields.
     part: 'lecture' or 'materials'. prefix: the start of the field ids ('f-' on the proposal page). bag: the error bag.
     values: the texts to show, or null to show the old input. --}}
@php
    $shown = fn (string $name) => $values === null ? old($name) : ($values[$name] ?? null);
    $idOf = fn (string $name) => $prefix.$name;
    // The speaker's revision has no part 2, so its parts carry no numbers (R1-86).
    $numbered = ! str_starts_with($prefix, 'r');
@endphp
@if ($part === 'lecture')
    <h2 class="x-formhead">{{ $numbered ? '1. ' : '' }}The lecture</h2>
    <x-field name="title" :id="$idOf('title')" :bag="$bag" label="Topic or working title" mark="required" :value="$shown('title')" maxlength="{{ $limits['title'] }}" />
    <x-textarea name="description" :id="$idOf('description')" :bag="$bag" label="Short description" mark="required" rows="3" :value="$shown('description')" help="What is the lecture about, and why does it matter for students?" maxlength="{{ $limits['description'] }}" />
    <div class="x-two">
        <x-select name="level" :id="$idOf('level')" :bag="$bag" label="Intended students" mark="required" :options="\App\Models\LectureProposal::LEVELS" :value="$shown('level')" />
        <x-select name="format" :id="$idOf('format')" :bag="$bag" label="Format and length" mark="required" :options="\App\Models\LectureProposal::FORMATS" :value="$shown('format')" />
    </div>
    <x-textarea name="outcomes" :id="$idOf('outcomes')" :bag="$bag" label="What should students be able to do afterwards?" rows="2" :value="$shown('outcomes')" help="Two or three learning outcomes. Rough notes are fine." maxlength="{{ $limits['outcomes'] }}" />
@else
    <h2 class="x-formhead">{{ $numbered ? '3. ' : '' }}Materials and support</h2>
    <x-textarea name="materials_offer" :id="$idOf('materials_offer')" :bag="$bag" label="Materials you can contribute" rows="2" :value="$shown('materials_offer')" help="For example slides, a reading list, a case or an exercise." maxlength="{{ $limits['materials_offer'] }}" />
    <x-textarea name="support_wish" :id="$idOf('support_wish')" :bag="$bag" label="Support you would like from ERN" rows="2" :value="$shown('support_wish')" maxlength="{{ $limits['support_wish'] }}" />
@endif
