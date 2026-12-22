@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Program of '.$conference->name.' | Admin area'])

@section('panel')
    @include('admin.conference._nav', ['part' => 'program'])
    @php
        // The error of a room stands at its field: the hidden field says which of the forms was sent. A refused removal has no field:
        // the notice at the top of the page says it.
        $sent = old('room_form');
        $sent = is_string($sent) && $errors->getBag('room')->hasAny(['name', 'position']) ? $sent : null;
    @endphp
    <div class="x-card x-stack" style="gap:1rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Program of {{ $conference->name }}</h2>
            <a class="btn btn-primary x-btn-sm" href="{{ route('admin.conference.program.sessions.create', $conference) }}">Add a session</a>
        </div>
        <p class="x-small x-muted" style="margin:0">All times are {{ $conference->time_label }} ({{ $conference->timezone }}).</p>
    </div>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Publishing</h2>
        @if ($conference->programIsPublished())
            <p style="margin:0">The program is public. Changes show at once.</p>
            <form method="POST" action="{{ route('admin.conference.program.offline', $conference) }}">
                @csrf
                <button class="btn btn-outline x-btn-sm" type="submit">Take the program offline</button>
            </form>
        @else
            <p style="margin:0">The program is not public yet.</p>
            <form method="POST" action="{{ route('admin.conference.program.publish', $conference) }}">
                @csrf
                <button class="btn btn-primary x-btn-sm" type="submit">Publish the program</button>
            </form>
        @endif
        @if ($conference->isDraft())
            <p class="x-small x-muted" style="margin:0">The conference itself is still a draft, so nothing is public yet.</p>
        @endif
    </div>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Rooms</h2>
        @forelse ($rooms as $room)
            <div class="x-row" style="align-items:flex-end;flex-wrap:wrap">
                <form class="x-row" style="align-items:flex-end;flex-wrap:wrap" method="POST" action="{{ route('admin.conference.program.rooms.update', [$conference, $room]) }}">
                    @csrf
                    @method('PUT')
                    @php($mine = $sent === (string) $room->id)
                    <input type="hidden" name="room_form" value="{{ $room->id }}">
                    <input type="hidden" name="seen" value="{{ $mine ? \App\Support\SeenStamp::field($room, ['name', 'position']) : \App\Support\SeenStamp::of($room, ['name', 'position']) }}">
                    <x-field name="name" :id="'room-name-'.$room->id" label="Room name" :value="$mine ? old('name') : $room->name" :bag="$mine ? 'room' : 'default'" />
                    <x-field name="position" :id="'room-position-'.$room->id" label="Order" type="number" min="0" max="65535" :value="$mine ? old('position') : $room->position" :bag="$mine ? 'room' : 'default'" />
                    <button class="btn btn-outline x-btn-sm" type="submit">Rename<span class="x-vh"> {{ $room->name }}</span></button>
                </form>
                <form method="POST" action="{{ route('admin.conference.program.rooms.destroy', [$conference, $room]) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline x-btn-sm" type="submit">Remove<span class="x-vh"> {{ $room->name }}</span></button>
                </form>
            </div>
        @empty
            <p class="x-muted" style="margin:0">No rooms yet.</p>
        @endforelse

        <form class="x-row" style="align-items:flex-end;flex-wrap:wrap" method="POST" action="{{ route('admin.conference.program.rooms.store', $conference) }}">
            @csrf
            <input type="hidden" name="room_form" value="new">
            <x-field name="name" id="room-name-new" label="New room" placeholder="Main Hall" :value="$sent === 'new' ? old('name') : null" :bag="$sent === 'new' ? 'room' : 'default'" />
            <x-field name="position" id="room-position-new" label="Order" type="number" min="0" max="65535" :value="$sent === 'new' ? old('position') : $rooms->count() + 1" :bag="$sent === 'new' ? 'room' : 'default'" />
            <button class="btn btn-primary x-btn-sm" type="submit">Add a room</button>
        </form>
    </div>

    @if ($warnings !== [])
        <div class="x-card x-stack" style="gap:.5rem">
            <h2 class="x-card-h" style="margin:0">Notes on the program</h2>
            <p class="x-small x-muted" style="margin:0">These do not stop you. Open the talks of a session to see which ones.</p>
            <p style="margin:0">{{ count($warnings) }} {{ count($warnings) === 1 ? 'talk or item has' : 'talks or items have' }} a note.</p>
        </div>
    @endif

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Sessions</h2>
        @forelse ($days as $day => $sessions)
            <div class="x-stack" style="gap:.5rem">
                <h3 class="x-h3" style="margin:0">{{ \Illuminate\Support\Carbon::parse($day)->format('l j F Y') }}</h3>
                <ul class="x-admlist">
                    @foreach ($sessions as $session)
                        <li>
                            <span>{{ $session->startsIn($conference->timezone)->format('H:i') }} to {{ $session->endsIn($conference->timezone)->format('H:i') }}:
                                {{ $session->title }}
                                <span class="x-tag x-grey">{{ $session->kindLabel() }}</span>
                                @if ($session->stream_url)
                                    <span class="x-tag">Watch online</span>
                                @endif
                                @if ($session->isOutsideDays($conference))
                                    <span class="x-tag x-grey">Outside the conference days</span>
                                @endif
                                @php($talks = (int) ($talkCounts[$session->id] ?? 0))
                                <span class="x-tag x-grey">{{ $talks }} {{ $talks === 1 ? 'talk' : 'talks' }}</span>
                                @if ($session->note)
                                    <small class="x-muted">{{ $session->note }}</small>
                                @endif
                            </span>
                            <span class="x-row">
                                <a class="x-link" href="{{ route('admin.conference.program.talks.index', [$conference, $session]) }}">Talks<span class="x-vh"> in {{ $session->title }}</span></a>
                                <a class="x-link" href="{{ route('admin.conference.program.sessions.edit', [$conference, $session]) }}">Edit<span class="x-vh"> {{ $session->title }}</span></a>
                                <a class="x-link" href="{{ route('admin.conference.program.sessions.delete', [$conference, $session]) }}">Remove<span class="x-vh"> {{ $session->title }}</span></a>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @empty
            <p class="x-muted" style="margin:0">No sessions yet.</p>
        @endforelse
    </div>
@endsection
