@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Program of '.$conference->name.' | Admin area'])

@section('panel')
    @include('admin.conference._nav', ['part' => 'program'])
    @php($roomErrors = $errors->getBag('room')->all())
    <div class="x-card x-stack" style="gap:1rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Program of {{ $conference->name }}</h2>
            <a class="btn btn-primary x-btn-sm" href="{{ route('admin.conference.program.sessions.create', $conference) }}">Add a session</a>
        </div>
        <p class="x-small x-muted" style="margin:0">All times are {{ $conference->time_label }} ({{ $conference->timezone }}).</p>
    </div>

    <div class="x-card x-stack" style="gap:1rem">
        <h2 class="x-card-h" style="margin:0">Rooms</h2>
        @if ($roomErrors !== [])
            <div role="alert" class="x-stack" style="gap:.25rem">
                @foreach ($roomErrors as $message)
                    <p class="x-small" style="margin:0;color:hsl(var(--destructive))">{{ $message }}</p>
                @endforeach
            </div>
        @endif
        @forelse ($rooms as $room)
            <div class="x-row" style="align-items:flex-end;flex-wrap:wrap">
                <form class="x-row" style="align-items:flex-end;flex-wrap:wrap" method="POST" action="{{ route('admin.conference.program.rooms.update', [$conference, $room]) }}">
                    @csrf
                    @method('PUT')
                    <x-field name="name" :id="'room-name-'.$room->id" label="Room name" :value="$room->name" />
                    <x-field name="position" :id="'room-position-'.$room->id" label="Order" type="number" min="0" max="65535" :value="$room->position" />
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
            <x-field name="name" id="room-name-new" label="New room" placeholder="Main Hall" />
            <x-field name="position" id="room-position-new" label="Order" type="number" min="0" max="65535" :value="$rooms->count() + 1" />
            <button class="btn btn-primary x-btn-sm" type="submit">Add a room</button>
        </form>
    </div>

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
                                @if ($session->note)
                                    <small class="x-muted">{{ $session->note }}</small>
                                @endif
                            </span>
                            <span class="x-row">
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
