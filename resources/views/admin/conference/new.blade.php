@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'New conference | Admin area'])

@section('panel')
    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" novalidate action="{{ route('admin.conference.store') }}">
        @csrf
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">New conference</h2>
            <a class="x-link" href="{{ route('admin.conference.index') }}">Back to the conferences</a>
        </div>

        <div class="x-two">
            <x-field name="name" label="Short name" :value="old('name')" placeholder="ERNC28" help="Letters and digits only. It becomes the address, in small letters." mark="required" />
            <x-field name="theme" label="Theme" :value="old('theme')" mark="required" />
        </div>
        <x-field name="place" label="Place" :value="old('place')" placeholder="University, city, country" mark="required" />
        <div class="x-two">
            <x-field name="start_date" label="First day" type="date" :value="old('start_date')" mark="required" />
            <x-field name="end_date" label="Last day" type="date" :value="old('end_date')" mark="required" />
        </div>
        <x-select name="mode" label="Format" :options="['In person', 'Online', 'Hybrid']" :value="old('mode')" mark="required" />
        <div class="x-two">
            <x-select name="timezone" label="Time zone" :options="$zones" :value="old('timezone')" mark="required" />
            <x-field name="time_label" label="Time zone name shown" :value="old('time_label')" help="For example Raleigh time" mark="required" />
        </div>

        <p class="x-small x-muted" style="margin:0">The conference starts as a draft. Call for Abstracts, submission form, program and sponsors are added step by step and published when ready.</p>
        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit">Create as a draft</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.index') }}">Cancel</a>
        </div>
    </form>
@endsection
