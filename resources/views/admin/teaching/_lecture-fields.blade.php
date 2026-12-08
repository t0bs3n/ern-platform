{{-- The fields of one lecture, for "Add a lecture" and the edit page (R3-11). $lecture is null on an add. --}}
@php
    $local = $lecture?->startsLocal($series->timezone);
@endphp
<div class="x-two">
    <x-field name="number" type="number" label="Lecture number" :value="old('number', $lecture?->number ?? $nextNumber)" mark="required" min="1" max="20" />
    <x-field name="minutes" type="number" label="Length in minutes" :value="old('minutes', $lecture?->minutes ?? 45)" mark="required" min="15" max="180" />
</div>
<div class="x-two">
    <x-field name="date" type="date" label="Date" :value="old('date', $local?->format('Y-m-d'))" mark="required" help="In the time zone of the series: {{ $series->timezone }}." />
    <x-field name="time" type="time" label="Start time" :value="old('time', $local?->format('H:i') ?? '16:00')" mark="required" />
</div>
<x-field name="topic" label="Topic" :value="old('topic', $lecture?->topic)" mark="required" />
<x-field name="topic_description" label="One-line description" :value="old('topic_description', $lecture?->topic_description)" mark="optional" />
<x-textarea name="questions" label="Questions to discuss" :value="old('questions', $lecture?->questions)" rows="4" mark="optional" help="One per line, at most 5." />
<x-select name="teaching_unit_id" label="Teaching unit" :options="$units->all()" :value="old('teaching_unit_id', $lecture?->teaching_unit_id)" placeholder="No teaching unit yet" mark="optional" />
