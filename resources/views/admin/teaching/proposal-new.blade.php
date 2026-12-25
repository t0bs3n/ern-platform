@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Add a proposal by hand | Teaching | Admin area'])

@php
    use App\Models\LectureProposal;
    $startSteps = [0 => LectureProposal::STEPS[0], 2 => LectureProposal::STEPS[2], 3 => LectureProposal::STEPS[3]];
    $startChosen = \App\Support\Input::text(old('start_step', '2'));
    $confirmId = $duplicate !== null ? (int) $duplicate : old('confirm_duplicate');
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'proposals'])
    <form class="x-card x-form" method="POST" action="{{ route('admin.teaching.proposals.store') }}" novalidate>
        @csrf
        <h2 class="x-card-h">Add a proposal by hand</h2>
        <p class="x-small x-muted" style="margin:0">For a speaker selected outside the platform. The speaker can then see the lecture, give permissions and send materials through a private link.</p>
        <p class="x-small x-muted" style="margin:0">Fields marked with <span class="x-req">*</span> are required.</p>

        @if ($duplicate !== null)
            <div class="x-notice" style="padding:0" role="alert">
                <x-icon name="x" />
                <div>A proposal with this e-mail address and this title exists already. <a href="{{ route('admin.teaching.proposals.show', (int) $duplicate) }}">Open the existing proposal</a>. To add it anyway, press “Add the proposal” again.</div>
            </div>
        @endif
        @if (filled($confirmId))
            <input type="hidden" name="confirm_duplicate" value="{{ $confirmId }}">
        @endif

        @include('teaching.partials.proposal-fields', ['part' => 'lecture', 'prefix' => 'p-', 'bag' => 'default', 'values' => null])

        <h2 class="x-formhead">2. The speaker</h2>
        <div class="x-two">
            <x-field name="name" id="p-name" label="Name" mark="required" :value="old('name')" maxlength="{{ $limits['name'] }}" />
            <x-field name="email" id="p-email" label="E-mail address" mark="required" type="email" :value="old('email')" placeholder="you@university.edu" maxlength="{{ $limits['email'] }}" />
        </div>
        <x-textarea name="expertise" id="p-expertise" label="Your expertise on the topic" rows="2" :value="old('expertise')" maxlength="{{ $limits['expertise'] }}" />
        <div class="x-two">
            <x-field name="availability" id="p-availability" label="Availability in autumn" :value="old('availability')" placeholder="For example: October, not on 20 October" maxlength="{{ $limits['availability'] }}" />
            <x-field name="timezone_note" id="p-timezone_note" label="Your time zone" :value="old('timezone_note')" placeholder="For example: Eastern Time" maxlength="{{ $limits['timezone_note'] }}" />
        </div>

        @include('teaching.partials.proposal-fields', ['part' => 'materials', 'prefix' => 'p-', 'bag' => 'default', 'values' => null])

        <h2 class="x-formhead">4. On the platform</h2>
        <x-select name="lecture_series_id" id="p-lecture_series_id" label="Autumn series" placeholder="No series" :options="$seriesOptions" :value="old('lecture_series_id', $defaultSeries)" />
        <fieldset class="x-stack" style="gap:.5rem;border:0;padding:0;margin:0">
            <legend>Start at step <span class="x-req" aria-hidden="true">*</span></legend>
            @foreach ($startSteps as $value => $text)
                <label class="x-check" for="p-start_step-{{ $value }}"><input type="radio" id="p-start_step-{{ $value }}" name="start_step" value="{{ $value }}" @checked($startChosen === (string) $value)><span>{{ $text }}</span></label>
            @endforeach
            <x-field-error name="start_step" id="p-start_step" />
        </fieldset>
        <div>
            <label class="x-check" for="p-publish_agreed"><input type="checkbox" id="p-publish_agreed" name="publish_agreed" value="1" @checked(old('publish_agreed') === '1') @if ($errors->has('publish_agreed')) aria-invalid="true" aria-describedby="p-publish_agreed-err" @endif><span>The speaker agreed that name, title and description are published. <span class="x-req" aria-hidden="true">*</span></span></label>
            <x-field-error name="publish_agreed" id="p-publish_agreed" />
        </div>
        <div>
            <label class="x-check" for="p-send_link"><input type="checkbox" id="p-send_link" name="send_link" value="1" aria-describedby="p-send_link-help" @checked(old('send_link') === '1')><span>Send the speaker the link now</span></label>
            <small class="x-muted" id="p-send_link-help">Check the address first. Anyone with the link can see and change this proposal.</small>
        </div>

        <div><button class="btn btn-primary" type="submit">Add the proposal</button></div>
    </form>
@endsection
