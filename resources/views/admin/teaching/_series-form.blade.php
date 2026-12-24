{{-- "New series" ($series is null) and the settings of one series (R3-11). One form at a time on the page. --}}
@php
    use App\Models\LectureSeries;

    $locked = $series !== null && ($series->isPublished() || $series->lectures->isNotEmpty());
    $date = fn (string $name) => old($name, $series?->{$name}?->format('Y-m-d'));
@endphp
<form class="x-card x-stack" style="gap:1rem;max-width:44rem" method="POST" novalidate
    action="{{ $series === null ? route('admin.teaching.program.store') : route('admin.teaching.program.update', $series) }}">
    @csrf
    @if ($series !== null)
        @method('PUT')
        <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($series, \App\Http\Controllers\Admin\LectureSeriesAdminController::FORM_COLUMNS) }}">
    @endif
    <h2 class="x-card-h" style="margin:0">{{ $series === null ? 'New series' : 'Series '.$series->year }}</h2>
    @if ($locked)
        <p class="x-small x-muted" style="margin:0">The year and the time zone can change only in a draft series without lectures.</p>
        <p style="margin:0"><strong>Year:</strong> {{ $series->year }} · <strong>Time zone:</strong> {{ $series->timezone }}</p>
    @else
        <div class="x-two">
            <x-field name="year" type="number" label="Year" :value="old('year', $series?->year ?? (int) now()->format('Y') + 1)" mark="required" min="{{ LectureSeries::FIRST_YEAR }}" max="{{ LectureSeries::LAST_YEAR }}" />
            <x-select name="timezone" label="Time zone" :options="DateTimeZone::listIdentifiers()" :value="old('timezone', $series?->timezone ?? LectureSeries::DEFAULT_TIMEZONE)" mark="required" placeholder="Choose a time zone" help="Lecture times are entered and shown in this zone." />
        </div>
    @endif
    <x-field name="schedule_note" label="Schedule note" :value="old('schedule_note', $series?->schedule_note ?? LectureSeries::DEFAULT_NOTE)" mark="required" />
    <label class="x-check" for="f-takes_proposals">
        <input type="checkbox" id="f-takes_proposals" name="takes_proposals" value="1" @checked(old('schedule_note') !== null ? (bool) old('takes_proposals') : ($series?->takes_proposals ?? false))>
        <span>Takes proposals</span>
    </label>
    @error('takes_proposals')<span class="x-err">{{ $message }}</span>@enderror
    <fieldset class="x-stack" style="gap:1rem;border:0;padding:0;margin:0">
        <legend class="x-card-h" style="font-size:1rem">Call dates</legend>
        <div class="x-two">
            <x-field name="call_closes_on" type="date" label="Proposals until" :value="$date('call_closes_on')" mark="optional" />
            <x-field name="selection_period" label="Selection" :value="old('selection_period', $series?->selection_period)" mark="optional" placeholder="March 2027, all proposals together" />
        </div>
        <div class="x-two">
            <x-field name="answer_by" type="date" label="Your answer by" :value="$date('answer_by')" mark="optional" />
            <x-field name="dates_agreed_by" label="Dates agreed by" :value="old('dates_agreed_by', $series?->dates_agreed_by)" mark="optional" placeholder="the end of April 2027" />
        </div>
    </fieldset>
    <x-textarea name="across_questions" label="Across the series" :value="old('across_questions', $series?->across_questions)" rows="4" mark="optional" help="Questions for the essay. One per line, at most 10." />
    <div class="x-row"><button class="btn btn-primary" type="submit">{{ $series === null ? 'Create the series' : 'Save the series' }}</button>@if ($series === null && $all->isNotEmpty())<a class="x-link" href="{{ route('admin.teaching.program') }}">Cancel</a>@endif</div>
</form>
