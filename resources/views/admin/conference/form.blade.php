@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Edit '.$conference->name.' | Admin area'])

@section('panel')
    @include('admin.conference._nav', ['part' => 'details'])
    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" novalidate action="{{ route('admin.conference.update', $conference) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($conference, \App\Http\Controllers\Admin\ConferenceAdminController::FORM_COLUMNS) }}">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Edit {{ $conference->name }}@if ($conference->isDraft()) <span class="x-tag x-grey">Draft, not public</span>@endif</h2>
            <a class="x-link" href="{{ route('admin.conference.index') }}">Back to the conferences</a>
        </div>

        <x-field name="theme" label="Theme" :value="old('theme', $conference->theme)" mark="required" />
        <x-field name="place" label="Place" :value="old('place', $conference->place)" mark="required" />
        <x-field name="mode" label="Format" :value="old('mode', $conference->mode)" help="For example: In person, Online, Hybrid" mark="required" />
        <x-field name="host" label="Host" :value="old('host', $conference->host)" />
        <div class="x-two">
            <x-field name="start_date" label="First day" type="date" :value="old('start_date', $conference->start_date?->format('Y-m-d'))" mark="required" />
            <x-field name="end_date" label="Last day" type="date" :value="old('end_date', $conference->end_date?->format('Y-m-d'))" mark="required" />
        </div>
        <x-field name="hero_note" label="Short line under the title" :value="old('hero_note', $conference->hero_note)" help="For example: 163 participants from 29 countries. At most 120 characters." />
        <div class="x-two">
            <x-select name="timezone" label="Time zone" :options="$zones" :value="old('timezone', $conference->timezone)" mark="required" />
            <x-field name="time_label" label="Time zone name shown" :value="old('time_label', $conference->time_label)" help="For example Raleigh time" mark="required" />
        </div>
        <x-textarea name="program_note" label="Note before the program is published" :value="old('program_note', $conference->program_note)" rows="5" help="Shown on the Program tab until you publish the program. You can use Markdown. At most 5000 characters." />
        @unless ($conference->isDraft())
        <fieldset class="x-fieldset" id="f-status" @error('status') aria-describedby="f-status-err" @enderror>
            <legend>Status</legend>
            @foreach ([\App\Models\Conference::UPCOMING => 'Upcoming: the earliest one is shown as the next conference', \App\Models\Conference::PAST => 'Past: shown in the archive'] as $value => $text)
                <label class="x-check" for="f-status-{{ $value }}"><input type="radio" id="f-status-{{ $value }}" name="status" value="{{ $value }}" @checked(old('status', $conference->status) === $value)><span>{{ $text }}</span></label>
            @endforeach
            <x-field-error name="status" id="f-status" />
        </fieldset>
        @endunless

        <fieldset class="x-fieldset" id="f-kd" @error('key_dates') aria-describedby="f-kd-err" @enderror>
            <legend>Key dates <small>Shown on the conference page, the start page and under "Coming up". Leave a row empty to drop it.</small></legend>
            @php $rows = old('key_dates', collect($conference->key_dates ?? [])->values()->all()); @endphp
            @for ($i = 0; $i < max(6, count($rows) + 2); $i++)
                <div class="x-two">
                    <x-field :name="'key_dates.'.$i.'.label'" :id="'f-kd-'.$i.'-label'" label="Date {{ $i + 1 }}: what happens" :value="$rows[$i]['label'] ?? ''" />
                    <x-field :name="'key_dates.'.$i.'.date'" :id="'f-kd-'.$i.'-date'" label="Date {{ $i + 1 }}: day" type="date" :value="$rows[$i]['date'] ?? ''" />
                </div>
            @endfor
            <x-field-error name="key_dates" id="f-kd" />
        </fieldset>

        <fieldset class="x-fieldset" id="f-submissions">
            <legend>Submissions <small>The Submit tab can lead to the form on this site. Times are in the time zone of this conference.</small></legend>
            <input type="hidden" name="submissions_form" value="1">
            @php
                $deadline = $conference->submission_deadline_at ? \Carbon\CarbonImmutable::instance($conference->submission_deadline_at)->setTimezone($conference->timezone) : null;
                $strandText = old('submission_strands', implode("\n", $conference->submission_strands ?? []));
            @endphp
            <div>
                <label class="x-check" for="f-submissions_on_platform"><input type="checkbox" id="f-submissions_on_platform" name="submissions_on_platform" value="1" @checked(old('submissions_form') !== null ? old('submissions_on_platform') === '1' : (bool) $conference->submissions_on_platform) aria-describedby="f-submissions_on_platform-help{{ $errors->has('submissions_on_platform') ? ' f-submissions_on_platform-err' : '' }}" @if ($errors->has('submissions_on_platform')) aria-invalid="true" @endif><span>Take submissions on this site</span></label>
                <small class="x-muted" id="f-submissions_on_platform-help">Off: this site takes no submissions. Until the deadline the Submit tab leads to the form on the old website, as long as that exists. After it, the tab says that the call is closed.</small>
                <x-field-error name="submissions_on_platform" id="f-submissions_on_platform" />
            </div>
            <div class="x-two">
                <x-field name="submission_deadline_day" label="Deadline: day" type="date" :value="old('submission_deadline_day', $deadline?->format('Y-m-d'))" />
                <x-field name="submission_deadline_time" label="Deadline: time" type="time" :value="old('submission_deadline_time', $deadline?->format('H:i'))" help="For example 23:59." />
            </div>
            <div class="x-two">
                <x-field name="decisions_on" label="Decisions on" type="date" :value="old('decisions_on', $conference->decisions_on?->format('Y-m-d'))" />
                <x-field name="revisions_due_on" label="Revised abstracts due on" type="date" :value="old('revisions_due_on', $conference->revisions_due_on?->format('Y-m-d'))" />
            </div>
            <x-field name="register_by_on" label="Authors register by" type="date" :value="old('register_by_on', $conference->register_by_on?->format('Y-m-d'))" />
            <x-textarea name="submission_strands" label="Strands" :value="$strandText" rows="5" help="One per line, at least 1 and at most 8, each at most 80 characters." />
            <x-field name="submission_word_limit" label="Word limit" type="number" :value="old('submission_word_limit', $conference->submission_word_limit)" help="From 100 to 2,000. It counts the six sections and the references." mark="required" />
        </fieldset>

        <fieldset class="x-fieldset" id="f-registration">
            <legend>Registration <small>The Registration tab hands visitors over to the host's page. Nothing is paid or stored here. Leave the host empty for no tab.</small></legend>
            <x-field name="registration_host" label="Host" :value="old('registration_host', $conference->registration_host)" help="For example NC State University. Without it there is no Registration tab." />
            <div class="x-two">
                <x-field name="registration_button" label="Button text" :value="old('registration_button', $conference->registration_button)" help="For example Register at NC State" />
                <x-field name="registration_opens_on" label="Registration opens on" type="date" :value="old('registration_opens_on', $conference->registration_opens_on?->format('Y-m-d'))" help="The button becomes a link on this day, in the conference's time zone. Add it under Key dates too, so it shows in the events calendar." />
            </div>
            <x-field name="registration_url" label="Address of the host's registration page" type="url" :value="old('registration_url', $conference->registration_url)" help="Starts with https://. At most 500 characters." />
            @php $facts = old('registration_facts', $conference->registrationFacts()); @endphp
            <div class="x-stack" style="gap:.75rem" id="f-facts">
                <p class="x-small x-muted" style="margin:0">Facts shown on the tab, for example Opens, Fees, Presenters, Online presenters. Leave a row empty to drop it.</p>
                @for ($i = 0; $i < 8; $i++)
                    <div class="x-two">
                        <x-field :name="'registration_facts.'.$i.'.label'" :id="'f-rf-'.$i.'-label'" label="Fact {{ $i + 1 }}: name" :value="$facts[$i]['label'] ?? ''" />
                        <x-field :name="'registration_facts.'.$i.'.text'" :id="'f-rf-'.$i.'-text'" label="Fact {{ $i + 1 }}: text" :value="$facts[$i]['text'] ?? ''" />
                    </div>
                @endfor
                <x-field-error name="registration_facts" id="f-facts" />
            </div>
        </fieldset>

        <div class="x-row"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>

    @if ($conference->isDraft())
        <form class="x-card x-stack" style="gap:.75rem;max-width:48rem" method="POST" action="{{ route('admin.conference.publish', $conference) }}">
            @csrf
            <h2 class="x-card-h" style="margin:0">Publish the conference</h2>
            <p class="x-small x-muted" style="margin:0">{{ $conference->name }} is a draft. Nobody but the conference team sees it. After you publish it, it shows in the events calendar at once, and on the page Conferences and the start page once it is the next conference.</p>
            <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Publish the conference</button></div>
        </form>
    @endif
@endsection
