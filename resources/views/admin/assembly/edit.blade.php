@php
    $draft = $assembly === null || $assembly->isDraft();
    $canceled = $assembly?->status === \App\Models\Assembly::CANCELED;
    $local = $assembly?->localStart();
    $formats = \App\Models\Assembly::FORMATS;
    $chosenFormat = old('format', $assembly?->format);
@endphp
@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => ($assembly === null ? 'Prepare an assembly' : 'General Assembly').' | Admin area'])

@section('panel')
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <div class="x-row x-between">
            <div>
                @if ($assembly !== null)
                    <span class="x-item-meta">{{ $assembly->statusLabel() }}</span>
                @endif
                <h2 class="x-card-h" style="margin:.125rem 0 0">{{ $assembly === null ? 'Prepare an assembly' : $assembly->title }}</h2>
            </div>
            <a class="x-link" href="{{ route('admin.assembly.index') }}">Back to the assemblies</a>
        </div>

        @if ($canceled)
            <div class="x-card x-stack" style="gap:.75rem">
                <p style="margin:0">This assembly was canceled. It can no longer be changed.</p>
                <p style="margin:0">Tell the members with an e-mail to all members.</p>
            </div>
        @endif

        @if ($assembly !== null && ! $draft)
            <div class="x-card x-stack" style="gap:1rem">
                <p class="x-small" style="margin:0">The invitation has gone out. To change date, place or agenda, cancel this assembly and invite again.</p>
                <dl class="x-facts x-small">
                    <div><dt>Date</dt><dd>{{ $local->format('j F Y') }}</dd></div>
                    <div><dt>Time</dt><dd>{{ $local->format('H:i') }} ({{ \App\Calendar\CalendarEntry::zoneName($assembly->timezone) }})</dd></div>
                    <div><dt>Format</dt><dd>{{ $assembly->formatLabel() }}</dd></div>
                    @if (filled($assembly->place))
                        <div><dt>Place</dt><dd>{{ $assembly->place }}</dd></div>
                    @endif
                    @if (filled($assembly->video_link))
                        <div><dt>Video link</dt><dd style="overflow-wrap:anywhere">{{ $assembly->video_link }}</dd></div>
                    @endif
                    <div><dt>Agenda</dt><dd><ol style="margin:0;padding-left:1.25rem">@foreach ($assembly->agendaItems() as $item)<li>{{ $item }}</li>@endforeach</ol></dd></div>
                    <div><dt>The agenda names</dt><dd>
                        @foreach (\App\Models\Assembly::TOPIC_BOXES as $column => $label)
                            {{ $label }}: {{ $assembly->{$column} ? 'yes' : 'no' }}<br>
                        @endforeach
                    </dd></div>
                </dl>
            </div>
        @endif

        @if ($draft || ! $canceled)
            <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ $assembly === null ? route('admin.assembly.store') : route('admin.assembly.update', $assembly) }}">
                @csrf
                @if ($assembly !== null)
                    @method('PUT')
                @endif
                <x-field name="title" label="Title" :value="old('title', $assembly?->title)" mark="required" />
                @if ($draft)
                    <div class="x-two">
                        <x-field name="date" type="date" label="Date" :value="old('date', $local?->format('Y-m-d'))" mark="required" />
                        <x-field name="time" type="time" label="Time" :value="old('time', $local?->format('H:i') ?? '18:00')" mark="required" />
                    </div>
                    <x-select name="timezone" label="Time zone" :options="DateTimeZone::listIdentifiers()" :value="old('timezone', $assembly?->timezone ?? \App\Models\Assembly::DEFAULT_TIMEZONE)" mark="required" placeholder="Choose a time zone" />
                    <fieldset class="x-fieldset">
                        <legend>Format <span class="x-req" aria-hidden="true">*</span></legend>
                        @foreach ($formats as $value => $text)
                            <label class="x-check" for="f-format-{{ $value }}"><input type="radio" id="f-format-{{ $value }}" name="format" value="{{ $value }}" @checked($chosenFormat === $value) @if ($errors->has('format')) aria-invalid="true" aria-describedby="f-format-err" @endif><span>{{ $text }}</span></label>
                        @endforeach
                        @if ($errors->has('format'))
                            @php(\App\Support\FormErrorTargets::mark('f-format-in_person'))
                            <span class="x-err" id="f-format-err">{{ $errors->first('format') }}</span>
                        @endif
                    </fieldset>
                    <x-field name="place" label="Place" :value="old('place', $assembly?->place)" mark="optional" help="Needed for in-person and hybrid assemblies." />
                    <x-field name="video_link" type="text" label="Video link" :value="old('video_link', $assembly?->video_link)" mark="optional" help="Needed for hybrid and online assemblies. It must start with https://." autocomplete="off" />
                    <x-textarea name="agenda" label="Agenda" :value="old('agenda', $assembly?->agenda)" rows="8" mark="required" help="One item per line. The invitation lists them with numbers." />
                    <fieldset class="x-fieldset">
                        <legend>The agenda names</legend>
                        @foreach (\App\Models\Assembly::TOPIC_BOXES as $column => $label)
                            <label class="x-check" for="f-{{ $column }}"><input type="checkbox" id="f-{{ $column }}" name="{{ $column }}" value="1" @checked(old($column, $assembly?->{$column}) ? true : false)><span>{{ $label }}</span></label>
                        @endforeach
                        <small class="x-muted">A decision on these is only possible when the invitation names it (statutes § 13 (5)).</small>
                    </fieldset>
                @endif
                <x-textarea name="board_message" label="Words of the board in the invitation" :value="old('board_message', $assembly?->board_message)" rows="6" mark="optional" />
                <div class="x-row"><button class="btn btn-primary" type="submit">Save the assembly</button></div>
            </form>
        @endif

        @if ($assembly !== null && $draft)
            <form method="POST" action="{{ route('admin.assembly.destroy', $assembly) }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-outline" type="submit">Delete the draft</button>
            </form>
        @endif

        @if ($assembly?->status === \App\Models\Assembly::INVITED)
            <div class="x-row"><a class="btn btn-outline" href="{{ route('admin.assembly.cancel', $assembly) }}">Cancel the assembly</a></div>
        @endif
    </div>
@endsection
