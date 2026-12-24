{{-- Where a person of the atlas stands (R9-13). --}}
@if (\App\Atlas\PeopleDesk::objected($person))
    <span class="x-tag x-grey">Does not want to be listed</span>
@elseif ($person->state === \App\Models\Researcher::HELD)
    <span class="x-tag x-grey">To check</span>
@elseif (! $public)
    <span class="x-tag x-grey">Fewer than four public works</span>
@endif
