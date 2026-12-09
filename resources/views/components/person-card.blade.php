@props(['person'])
@php
    // A linked entry shows the profile's name and institution and nothing else from the profile (R8-18). The name links to the
    // researcher page only for a signed-in member and only when that account is listed.
    $researcher = null;
    if (\Illuminate\Support\Facades\Gate::allows('use-member-area') && $person->researcherSlug() !== null) {
        $researcher = route('members.show', $person->researcherSlug());
    }
    $affiliation = $person->shownAffiliation();
@endphp
<div class="x-member">
    @include('members._avatar', ['person' => $person, 'url' => $person->showsPhoto() ? route('about.person.photo', $person) : null])
    <div><strong>@if ($researcher)<a href="{{ $researcher }}">{{ $person->shownName() }}</a>@else{{ $person->shownName() }}@endif</strong>@if ($affiliation)<span>{{ $affiliation }}</span>@endif<em>{{ $person->role_title }}</em></div>
</div>
