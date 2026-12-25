@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Person | People | Database | Admin area'])

@php
    use App\Atlas\PeopleDesk;
    use App\Models\Researcher;
    $ticked = array_filter((array) old('works', []), 'is_string');
@endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'people'])
    <div class="x-cols">
        <div class="x-stack" style="gap:1rem">
            <div class="x-card">
                <div class="x-row x-between">
                    <h2 class="x-card-h" style="margin:0">{{ $person->name }}</h2>
                    <a class="x-link" href="{{ route('admin.database.people') }}">Back to the people</a>
                </div>
                @if ($person->institution)<p class="x-small" style="margin:.25rem 0 0">{{ $person->institution }}</p>@endif
                <div class="x-row" style="margin-top:.5rem">@include('admin.database._person-tag')</div>
                @if ($objected)
                    <p class="x-small" style="margin:.75rem 0 0">Taken out on {{ $person->objected_at?->format('j F Y') }}. This row keeps the person out of the atlas, also after a later import.</p>
                @endif
            </div>

            @if ($wantsOut)
                <div class="x-card" role="note">
                    <h2 class="x-card-h">{{ $objected ? 'There is still a note to read' : 'This person asked not to be listed' }}</h2>
                    <p class="x-small" style="margin:0">Somebody sent this through the form of the atlas. <a href="{{ route('admin.database.reports') }}">Read the note under Reports</a>.</p>
                </div>
            @endif

            @if ($person->state === Researcher::HELD && ! $objected)
                <div class="x-card">
                    <h2 class="x-card-h">Is this somebody who does not want to be listed?</h2>
                    @forelse ($similar as $other)
                        <p class="x-small">The name fits: <a href="{{ route('admin.database.people.show', $other->id) }}">{{ $other->name }}</a>, taken out on {{ $other->objected_at?->format('j F Y') }}.
                            @if ($person->orcid && $other->orcid && $person->orcid !== $other->orcid) Both have an ORCID, and they are different.@endif</p>
                    @empty
                        <p class="x-small">The row this name was compared with is no longer there.</p>
                    @endforelse
                    <p class="x-small">Compare the institution and the works. When in doubt, change nothing: the person stays hidden.</p>
                    <p class="x-small"><a href="{{ route('admin.database.entries', ['q' => $person->family_name]) }}">Look at the works under this name</a></p>
                    <form method="POST" action="{{ route('admin.database.people.release', $person->id) }}">
                        @csrf
                        <input type="hidden" name="seen" value="{{ $seen }}">
                        <div class="x-row">
                            <button class="btn btn-outline x-btn-sm" type="submit">A different person: show</button>
                            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.people.objection', $person->id) }}">The same person</a>
                        </div>
                    </form>
                </div>
            @endif

            @unless ($objected)
                <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.database.people.separate', $person->id) }}">
                    @csrf
                    <input type="hidden" name="seen" value="{{ is_string(old('seen')) ? old('seen') : $seen }}">
                    <fieldset class="x-fieldset" id="f-works" @error('works') aria-describedby="f-works-err" @enderror>
                        <legend>Works ({{ $works->count() + $others }})</legend>
                        <x-field-error name="works" id="f-works" />
                        @if ($works->isEmpty())
                            <p class="x-small x-muted">No works.</p>
                        @endif
                        <div class="x-stack x-ticks" style="gap:.5rem">
                            @foreach ($works as $work)
                                <div>
                                    <label class="x-check" for="f-{{ $work['key'] }}"><input type="checkbox" id="f-{{ $work['key'] }}" name="works[]" value="{{ $work['key'] }}" @checked(in_array($work['key'], $ticked, true))><span>{{ $work['title'] }}</span></label>
                                    <span class="x-small x-muted" style="display:block;padding-left:1.75rem">{{ implode(' · ', array_filter([$work['year'], $work['where'], $work['tag']])) }} · <a class="x-u" href="{{ $work['url'] }}">Open<span class="x-vh"> {{ $work['title'] }}</span></a></span>
                                </div>
                            @endforeach
                        </div>
                        @if ($others > 0)
                            <p class="x-small x-muted">{{ $others }} ERN {{ $others === 1 ? 'abstract that is' : 'abstracts that are' }} not public.</p>
                        @endif
                    </fieldset>
                    @if ($works->count() + $others > 1)
                        <h2 class="x-card-h" style="margin:0">These works are by somebody else</h2>
                        <p class="x-small" style="margin:0">Tick the works that are not by this person. Citations do not change. A later import does not undo it, and it no longer adds people to these works.</p>
                        <p class="x-small" style="margin:0">Does one of the two not want to be listed? Then move away the works of the <strong>other</strong> person and take this one out. New works from an import always come to this row.</p>
                        <h3 class="x-h3" style="margin:0">Give them to a new person</h3>
                        <div class="x-two">
                            <x-field name="name" label="Name" :value="old('name', $person->name)" />
                            <x-field name="family_name" label="Family name" :value="old('family_name', $person->family_name)" />
                        </div>
                        <x-field name="institution" label="Institution" :value="old('institution')" mark="optional" />
                        <div class="x-row"><button class="btn btn-outline" type="submit" name="do" value="move">Move to a new person</button></div>
                        {{-- Last: the Enter key in a field above presses the first button. --}}
                        <h3 class="x-h3" style="margin:0">Or only take them away</h3>
                        <div class="x-row"><button class="btn btn-outline" type="submit" name="do" value="remove">Remove from this person</button></div>
                    @endif
                </form>
            @endunless
        </div>
        <aside class="x-stack" style="gap:1rem">
            @if ($person->state !== Researcher::HELD || $objected)
                <div class="x-card">
                    <h2 class="x-card-h">People with a similar name</h2>
                    @include('admin.database._similar')
                    <p class="x-small x-muted" style="margin:.75rem 0 0">The comparison of names does not find names in other scripts (Arabic, Chinese, Greek, Hebrew, Japanese, Korean and more) in Latin letters, and not every other spelling.</p>
                </div>
            @endif
            @if (! $objected)
                <div class="x-card">
                    <h2 class="x-card-h">Does this person not want to be listed?</h2>
                    <p class="x-small"><a href="{{ route('admin.database.people.objection', $person->id) }}">Take out of the people view</a></p>
                </div>
            @elsecan('administer')
                <div class="x-card">
                    <h2 class="x-card-h">Does this person want no row at all?</h2>
                    <p class="x-small"><a href="{{ route('admin.database.people.delete', $person->id) }}">Delete this row</a></p>
                </div>
            @endif
        </aside>
    </div>
@endsection
