@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Edit teaching unit | Teaching | Admin area'])

@php
    use App\Calendar\CalendarEntry;
    use App\Models\TeachingUnit;
    use App\Teaching\UnitDraft;
    use App\Teaching\WithheldTalks;
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'library'])
    @if ($withheld)
        <div class="x-card x-stack" style="gap:1rem;max-width:44rem">
            <p style="margin:0">{{ WithheldTalks::MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.teaching.library') }}">Back to the teaching library</a>
        </div>
    @else
        @php
            $saved = $unit->draft_saved_at?->copy()->setTimezone(UnitDraft::TIMEZONE);
            // A forged list in the stamp shows as empty, never as an error page.
            $oldStamp = old('draft_saved_at', $stamp);
            $oldStamp = is_scalar($oldStamp) ? $oldStamp : '';
        @endphp
        <form class="x-card x-stack" style="gap:1rem;max-width:44rem" method="POST" novalidate action="{{ route('admin.teaching.units.update', $unit) }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="draft_saved_at" value="{{ $oldStamp }}">
            <div class="x-row x-between">
                <div>
                    <span class="x-item-meta">Edit teaching unit · {{ $unit->version_minor === null ? 'not published yet' : 'published version 1.'.$unit->version_minor }}@if ($saved) · draft for 1.{{ $next }} saved {{ $saved->format('j F Y, H:i') }} ({{ CalendarEntry::zoneName(UnitDraft::TIMEZONE) }})@endif</span>
                    <h2 class="x-card-h" style="margin:.125rem 0 0">{{ $content['title'] }}</h2>
                </div>
                <a class="x-link" href="{{ route('admin.teaching.library') }}">Back to the teaching library</a>
            </div>

            <x-field name="title" label="Title" :value="old('title', $content['title'])" mark="required" />
            <x-field name="speaker_line" label="Speakers and institutions" :value="old('speaker_line', $content['speaker_line'])" help="Shown under the title, as in the abstracts." />
            <div class="x-two">
                <div>
                    <x-field name="topic" label="Topic" :value="old('topic', $content['topic'])" list="unit-topics" autocomplete="off" />
                    <datalist id="unit-topics">
                        @foreach ($topics as $topic)
                            <option value="{{ $topic }}"></option>
                        @endforeach
                    </datalist>
                </div>
                <x-select name="level" label="Level" :options="TeachingUnit::LEVELS" :value="old('level', $content['level'])" />
            </div>
            <x-field name="prerequisites" label="Prerequisites" :value="old('prerequisites', $content['prerequisites'])" />

            <fieldset class="x-fieldset">
                <legend>In brief</legend>
                <x-textarea name="brief_start" label="Starting point" rows="2" :value="old('brief_start', $content['brief_start'])" />
                <x-textarea name="brief_purpose" label="Purpose" rows="2" :value="old('brief_purpose', $content['brief_purpose'])" />
                <x-textarea name="brief_conclusion" label="Conclusion" rows="2" :value="old('brief_conclusion', $content['brief_conclusion'])" />
            </fieldset>

            <x-textarea name="outcomes" label="Learning outcomes" rows="5" :value="old('outcomes', $content['outcomes'])" help="One per line. Shown on the unit page and in the teacher guide." />

            <fieldset class="x-fieldset">
                <legend>Questions</legend>
                <x-textarea name="questions_before" label="Before the lecture" rows="4" :value="old('questions_before', $content['questions_before'])" help="One per line." />
                <x-textarea name="questions_seminar" label="In the seminar" rows="4" :value="old('questions_seminar', $content['questions_seminar'])" help="One per line." />
            </fieldset>

            <x-textarea name="activity" label="Activity" rows="3" :value="old('activity', $content['activity'])" />

            <div class="x-row">
                <button class="btn btn-outline x-btn-sm" type="submit">Save the draft</button>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.units.preview', $unit) }}">Preview</a>
            </div>
        </form>
        @include('admin.teaching._readings')
        @include('admin.teaching._publish')
    @endif
@endsection
