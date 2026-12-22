@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Edit '.$slot->label().' | Admin area'])

@section('panel')
    @php
        $zone = $conference->timezone;
        $roomOptions = $rooms->pluck('name', 'id')->all();
    @endphp
    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" novalidate
        action="{{ route('admin.conference.program.talks.update', [$conference, $session, $slot]) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($slot, \App\Http\Controllers\Admin\ConferenceProgramSlotController::FORM_COLUMNS) }}">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Edit {{ $slot->label() }}</h2>
            <a class="x-link" href="{{ route('admin.conference.program.talks.index', [$conference, $session]) }}">Back to the talks</a>
        </div>
        @unless ($slot->isTalk())
            <x-field name="title" label="Title" :value="old('title', $slot->title)" mark="required" />
            <x-field name="speaker_line" label="Speaker line" :value="old('speaker_line', $slot->speaker_line)" mark="optional" help="Shown with the item, for example the name of the keynote speaker. Public." />
        @endunless
        <x-select name="room_id" label="Room" :options="$roomOptions" :value="old('room_id', $slot->conference_room_id)" :mark="$slot->isTalk() ? 'required' : 'optional'" :placeholder="$slot->isTalk() ? 'Please choose' : 'Every room'" />
        <div class="x-row" style="align-items:flex-start;flex-wrap:wrap">
            <x-field name="starts" label="Starts" type="time" :value="old('starts', $slot->startsIn($zone)->format('H:i'))" mark="required" />
            <x-field name="ends" label="Ends" type="time" :value="old('ends', $slot->endsIn($zone)->format('H:i'))" mark="required" />
        </div>
        <p class="x-small x-muted" style="margin:0">Times are {{ $conference->time_label }} ({{ $zone }}), on the day of the session.</p>
        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit">Save</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.program.talks.index', [$conference, $session]) }}">Cancel</a>
        </div>
    </form>
@endsection
