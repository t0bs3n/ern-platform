{{-- "People in the atlas" in the editor of an entry (R9-13). A suggestion is never ticked by itself. --}}
@php
    use App\Atlas\EntryPeople;
    $ticked = is_array(old('people')) ? array_filter(old('people'), 'is_string') : array_map(strval(...), $current);
    $counts = \App\Models\Researcher::query()->whereKey($people->keys())->withCount(['publications', 'abstracts'])->get(['id'])->mapWithKeys(fn ($person) => [$person->id => $person->publications_count + $person->abstracts_count]);
@endphp
<fieldset class="x-fieldset" id="f-people" @error('people') aria-describedby="f-people-err" @enderror>
    <legend>People in the atlas <small>Tick a person only when you are sure. Two people can share a name. The suggestions come from the saved author line.</small></legend>
    <x-field-error name="people" id="f-people" />
    <input type="hidden" name="{{ EntryPeople::SEEN }}" value="{{ is_string(old(EntryPeople::SEEN)) ? old(EntryPeople::SEEN) : EntryPeople::stamp($current) }}">
    <input type="hidden" name="people[]" value="">
    @if ($people->isEmpty())
        <p class="x-small x-muted">No person in the atlas fits the author line.</p>
    @endif
    <div class="x-stack x-ticks" style="gap:.25rem">
        @foreach ($people as $person)
            <label class="x-check" for="f-person-{{ $person->id }}"><input type="checkbox" id="f-person-{{ $person->id }}" name="people[]" value="{{ $person->id }}" @checked(in_array((string) $person->id, $ticked, true))><span>{{ implode(', ', array_filter([$person->name, $person->institution, \App\Atlas\PeopleDesk::number((int) ($counts[$person->id] ?? 0)), $person->state === \App\Models\Researcher::HELD ? 'to check, not public' : null])) }}</span></label>
        @endforeach
    </div>
    @if ($objected)
        <p class="x-small">A name in this author line fits somebody who does not want to be listed. That person is not offered here.</p>
    @endif
</fieldset>
