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
        @if ($fromSpeaker !== null)
            @include('admin.teaching._from-speaker')
        @endif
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

            <fieldset class="x-fieldset">
                <legend>Recording</legend>
                <div>
                    <x-field name="recording_url" label="Link to the recording" :value="old('recording_url', $content['recording_url'])" autocomplete="off" />
                    @if ($content['recording_url'])
                        <p class="x-small" style="margin:.25rem 0 0"><a class="x-link" href="{{ $content['recording_url'] }}" target="_blank" rel="noopener noreferrer">Open the recording</a></p>
                    @endif
                </div>
                <x-field name="recording_minutes" label="Length in minutes" type="number" min="1" max="180" style="max-width:8rem" :value="old('recording_minutes', $content['recording_minutes'])" help="The class plans and the unit page are built from this number." />
                <div class="x-two">
                    <x-field name="recorded_on" label="Recorded on" type="date" :value="old('recorded_on', $content['recorded_on'])" />
                    <x-field name="recorded_where" label="Where" :value="old('recorded_where', $content['recorded_where'])" help='For example "at ERNC26".' />
                </div>
                <x-textarea name="chapters" label="Chapters" mark="optional" rows="4" placeholder="0:00 Introduction" :value="old('chapters', $content['chapters_text'])" help="One per line: a time and a title. They only help to jump. The recording is never cut." />
            </fieldset>

            <fieldset class="x-fieldset">
                <legend>Transcript</legend>
                <x-textarea name="transcript" label="Transcript" mark="optional" rows="8" :value="old('transcript', $content['transcript'])" help="Paste WebVTT, SRT, or lines with a time and the text, for example 0:12 Welcome. Tags, settings and the repeated lines of automatic captions are removed." />
                <input type="hidden" name="transcript_checked" value="0">
                <label class="x-check" for="f-transcript_checked"><input type="checkbox" id="f-transcript_checked" name="transcript_checked" value="1" @checked(old('transcript_checked', $content['transcript_checked']) == '1') @error('transcript_checked') aria-invalid="true" aria-describedby="f-transcript_checked-err" @enderror><span>A person has checked the transcript</span></label>
                <x-field-error name="transcript_checked" id="f-transcript_checked" />
            </fieldset>

            <div class="x-row">
                <button class="btn btn-outline x-btn-sm" type="submit">Save the draft</button>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.units.preview', $unit) }}">Preview</a>
            </div>
        </form>
        @include('admin.teaching._readings')
        @include('admin.teaching._abstract')
        @include('admin.teaching._permissions')
        @include('admin.teaching._slides')
        @include('admin.teaching._publish')
        @can('administer')
            <p style="margin:0;max-width:44rem"><a class="x-link" href="{{ route('admin.teaching.units.delete', $unit) }}">Delete this teaching unit</a></p>
        @endcan
    @endif
@endsection
