@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => ($session->exists ? 'Edit '.$session->title : 'Add a session').' | Admin area'])

@section('panel')
    @php
        $isNew = ! $session->exists;
        $zone = $conference->timezone;
        $day = $isNew ? '' : $session->startsIn($zone)->format('Y-m-d');
        $starts = $isNew ? '' : $session->startsIn($zone)->format('H:i');
        $ends = $isNew ? '' : $session->endsIn($zone)->format('H:i');
    @endphp
    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" novalidate
        action="{{ $isNew ? route('admin.conference.program.sessions.store', $conference) : route('admin.conference.program.sessions.update', [$conference, $session]) }}">
        @csrf
        @unless ($isNew)
            @method('PUT')
            <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($session, \App\Http\Controllers\Admin\ConferenceProgramSessionController::FORM_COLUMNS) }}">
        @endunless
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">{{ $isNew ? 'Add a session to '.$conference->name : 'Edit '.$session->title }}</h2>
            <a class="x-link" href="{{ route('admin.conference.program.index', $conference) }}">Back to the program</a>
        </div>

        <x-field name="title" label="Title" :value="old('title', $session->title)" mark="required" help="For example Parallel session 1, Keynote or Lunch." />
        <x-select name="kind" label="Kind" :options="\App\Models\ConferenceSession::KINDS" :value="old('kind', $session->kind)" mark="required" />
        <x-field name="day" label="Day" type="date" :value="old('day', $day)" mark="required" help="The conference is on {{ $conference->datesText() }}." />
        <div class="x-row" style="align-items:flex-start;flex-wrap:wrap">
            <x-field name="starts" label="Starts" type="time" :value="old('starts', $starts)" mark="required" />
            <x-field name="ends" label="Ends" type="time" :value="old('ends', $ends)" mark="required" />
        </div>
        <p class="x-small x-muted" style="margin:0">Times are {{ $conference->time_label }} ({{ $zone }}).</p>
        <x-field name="note" label="Note" :value="old('note', $session->note)" mark="optional" help="Shown under the title of the session. At most 300 characters." />
        <x-field name="stream_url" label="Link to the public stream" type="url" :value="old('stream_url', $session->stream_url)" mark="optional"
            help="A YouTube or Twitch address, or the ERN Live page. Visitors see it as Watch online. Meeting links are not accepted." />

        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit">{{ $isNew ? 'Add the session' : 'Save' }}</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.program.index', $conference) }}">Cancel</a>
        </div>
    </form>
@endsection
