{{-- The preview (R5-03): nothing is stored or sent. Every typed value travels back as a hidden field, escaped by {{ }}.
     $action: as in _form (null on the page of a draft). $skip: the fields that are not sent back (the account's name and address, or the
     stored address of a draft). $revision (R5-12): the preview of a revision: its own sentence and buttons; the name and address are never sent back. --}}
@php
    $skip = $skip ?? ($member ? ['sub_name', 'sub_email'] : []);
    $onLink = $onLink ?? false;
    $revision = $revision ?? false;
@endphp
<div class="x-card">
    <p style="margin-bottom:.25rem"><strong>Not submitted yet.</strong> To send it, press "{{ $revision ? 'Submit the revision' : 'Submit now' }}" at the end of this page.</p>
    <p class="x-small x-muted" style="margin-bottom:.75rem">{{ $revision ? 'Check your revised abstract. This is how the final editor will see it.' : 'Check your abstract. This is how the reviewers will see it.' }}</p>
    @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
    <form method="POST" @if ($action !== null) action="{{ $action }}" @endif novalidate data-submit-form>
        @csrf
        @foreach (\App\Conference\SubmissionForm::textFields() as $field)
            @continue(in_array($field, $skip, true))
            <input type="hidden" name="{{ $field }}" value="{{ $typed[$field] }}">
        @endforeach
        @foreach ($typed['sub_days'] as $day)
            <input type="hidden" name="sub_days[]" value="{{ $day }}">
        @endforeach
        <input type="hidden" name="sub_registration" value="{{ $typed['sub_registration'] }}">
        <input type="hidden" name="sub_agreed" value="{{ $typed['sub_agreed'] }}">
        @unless ($onLink)
            {{-- For spam robots only: people never see or fill this field. --}}
            <div class="x-hp" aria-hidden="true">
                <label for="f-website">Leave this field empty</label>
                <input id="f-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
            </div>
        @endunless
        <div class="x-row" style="margin-top:1rem">
            <button class="btn btn-primary" type="submit" name="do" value="{{ $revision ? 'revision-submit' : 'submit' }}">{{ $revision ? 'Submit the revision' : 'Submit now' }}</button>
            <button class="btn btn-outline" type="submit" name="do" value="{{ $revision ? 'revision-edit' : 'edit' }}">Back to edit</button>
        </div>
    </form>
</div>
