@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Talks in '.$session->title.' | Admin area'])

@section('panel')
    @php
        $zone = $conference->timezone;
        $talkOld = $errors->hasBag('talk');
        $itemOld = $errors->hasBag('item');
        $defaultStarts = $session->startsIn($zone)->format('H:i');
        $defaultEnds = $session->endsIn($zone)->format('H:i');
        $roomOptions = $rooms->pluck('name', 'id')->all();
    @endphp
    @include('admin.conference._nav', ['part' => 'program'])
    <div class="x-card x-stack" style="gap:1rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Talks in {{ $session->title }}</h2>
            <a class="x-link" href="{{ route('admin.conference.program.index', $conference) }}">Back to the program</a>
        </div>
        <p class="x-small x-muted" style="margin:0">{{ $session->startsIn($zone)->format('l j F Y') }}, {{ $defaultStarts }} to {{ $defaultEnds }}. All times are {{ $conference->time_label }} ({{ $zone }}).</p>
        @if ($conference->programIsPublished())
            <p class="x-small" style="margin:0">The program is public. Changes show at once.</p>
        @else
            <p class="x-small" style="margin:0">The program is not public yet.</p>
        @endif

        @forelse ($slots as $slot)
            <div class="x-stack" style="gap:.25rem">
                <ul class="x-admlist">
                    <li>
                        <span>{{ $slot->startsIn($zone)->format('H:i') }} to {{ $slot->endsIn($zone)->format('H:i') }}:
                            {{ $slot->label() }}
                            @if ($slot->isTalk() && $slot->conferenceAbstract->status === \App\Models\ConferenceAbstract::DRAFT)
                                <span class="x-tag x-grey">Draft</span>
                            @elseif ($slot->isTalk() && $slot->conferenceAbstract->status === \App\Models\ConferenceAbstract::HIDDEN)
                                <span class="x-tag x-grey">Hidden</span>
                            @endif
                            <small class="x-muted">{{ $slot->room?->name ?? 'Every room' }}@if ($slot->speaker_line), {{ $slot->speaker_line }}@endif</small>
                        </span>
                        <span class="x-row">
                            <a class="x-link" href="{{ route('admin.conference.program.talks.edit', [$conference, $session, $slot]) }}">Edit<span class="x-vh"> {{ $slot->label() }}</span></a>
                            <form method="POST" action="{{ route('admin.conference.program.talks.destroy', [$conference, $session, $slot]) }}">
                                @csrf
                                @method('DELETE')
                                <button class="x-link" type="submit">Remove<span class="x-vh"> {{ $slot->label() }} from the program</span></button>
                            </form>
                        </span>
                    </li>
                </ul>
                @foreach ($warnings[$slot->id] ?? [] as $note)
                    <p class="x-small x-muted" style="margin:0">Note: {{ $note }}</p>
                @endforeach
            </div>
        @empty
            <p class="x-muted" style="margin:0">No talks or items in this session yet.</p>
        @endforelse
    </div>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Add a talk</h2>
        <form class="x-row" style="align-items:flex-end;flex-wrap:wrap" method="GET" action="{{ route('admin.conference.program.talks.index', [$conference, $session]) }}">
            <x-field name="q" id="talk-search" label="Search the abstracts" :value="$search" placeholder="Title or author" />
            <button class="btn btn-outline x-btn-sm" type="submit">Search</button>
        </form>
        @if ($rooms->isEmpty())
            <p class="x-muted" style="margin:0">Add a room first. A talk is placed in a room.</p>
        @elseif ($foundTotal === 0)
            <p class="x-muted" style="margin:0">{{ $search !== null ? 'No abstract without a place in the program matches.' : 'Every abstract of this conference has a place in the program.' }}</p>
        @else
            <form class="x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.conference.program.talks.store', [$conference, $session]) }}">
                @csrf
                <fieldset class="x-stack" style="gap:.5rem;border:0;padding:0;margin:0" id="talk-abstract" tabindex="-1" @if ($errors->getBag('talk')->has('abstract_id')) aria-describedby="talk-abstract-err" @endif>
                    <legend class="x-small x-muted">Abstracts without a place in the program{{ $foundTotal > $found->count() ? ' (the first '.$found->count().' of '.$foundTotal.', search to narrow down)' : '' }}</legend>
                    @foreach ($found as $abstract)
                        <label class="x-row" style="gap:.5rem;align-items:flex-start;flex-wrap:nowrap">
                            <input type="radio" name="abstract_id" value="{{ $abstract->id }}" @checked($talkOld && \App\Support\Input::text(old('abstract_id')) === (string) $abstract->id)>
                            <span>{{ $abstract->title }}
                                @if ($abstract->status === \App\Models\ConferenceAbstract::DRAFT)
                                    <span class="x-tag x-grey">Draft</span>
                                @elseif ($abstract->status === \App\Models\ConferenceAbstract::HIDDEN)
                                    <span class="x-tag x-grey">Hidden</span>
                                @endif
                                <small class="x-muted">{{ implode(', ', array_filter($abstract->authors, 'is_string')) }}</small>
                            </span>
                        </label>
                    @endforeach
                    <x-field-error name="abstract_id" id="talk-abstract" bag="talk" />
                </fieldset>
                <x-select name="room_id" id="talk-room" label="Room" :options="$roomOptions" :value="$talkOld ? old('room_id') : null" mark="required" bag="talk" />
                <div class="x-row" style="align-items:flex-start;flex-wrap:wrap">
                    <x-field name="starts" id="talk-starts" label="Starts" type="time" :value="$talkOld ? old('starts') : $defaultStarts" mark="required" bag="talk" />
                    <x-field name="ends" id="talk-ends" label="Ends" type="time" :value="$talkOld ? old('ends') : $defaultEnds" mark="required" bag="talk" />
                </div>
                <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Add the talk</button></div>
            </form>
        @endif
    </div>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Add an item</h2>
        <p class="x-small x-muted" style="margin:0">For a keynote, a break or anything else without an abstract.</p>
        <form class="x-stack" style="gap:1rem;max-width:48rem" method="POST" novalidate action="{{ route('admin.conference.program.items.store', [$conference, $session]) }}">
            @csrf
            <x-field name="title" id="item-title" label="Title" :value="$itemOld ? old('title') : null" mark="required" bag="item" />
            <x-field name="speaker_line" id="item-speaker" label="Speaker line" :value="$itemOld ? old('speaker_line') : null" mark="optional" bag="item" help="Shown with the item, for example the name of the keynote speaker. Public." />
            <x-select name="room_id" id="item-room" label="Room" :options="$roomOptions" :value="$itemOld ? old('room_id') : null" mark="optional" bag="item" placeholder="Every room" />
            <div class="x-row" style="align-items:flex-start;flex-wrap:wrap">
                <x-field name="starts" id="item-starts" label="Starts" type="time" :value="$itemOld ? old('starts') : $defaultStarts" mark="required" bag="item" />
                <x-field name="ends" id="item-ends" label="Ends" type="time" :value="$itemOld ? old('ends') : $defaultEnds" mark="required" bag="item" />
            </div>
            <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Add the item</button></div>
        </form>
    </div>
@endsection
