{{-- The preview (R5-03): nothing is stored or sent. Every typed value travels back as a hidden field, escaped by {{ }}. --}}
<div class="x-card">
    <p class="x-small x-muted" style="margin-bottom:.75rem">Check your abstract. This is how the reviewers will see it.</p>
    @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
    <form method="POST" action="{{ route('conferences.submit.send', $conference) }}" novalidate data-submit-form>
        @csrf
        @foreach (\App\Conference\SubmissionForm::textFields() as $field)
            @continue($member && in_array($field, ['sub_name', 'sub_email'], true))
            <input type="hidden" name="{{ $field }}" value="{{ $typed[$field] }}">
        @endforeach
        @foreach ($typed['sub_days'] as $day)
            <input type="hidden" name="sub_days[]" value="{{ $day }}">
        @endforeach
        <input type="hidden" name="sub_registration" value="{{ $typed['sub_registration'] }}">
        <input type="hidden" name="sub_agreed" value="{{ $typed['sub_agreed'] }}">
        {{-- For spam robots only: people never see or fill this field. --}}
        <div class="x-hp" aria-hidden="true">
            <label for="f-website">Leave this field empty</label>
            <input id="f-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
        </div>
        <div class="x-row" style="margin-top:1rem">
            <button class="btn btn-primary" type="submit" name="do" value="submit">Submit now</button>
            <button class="btn btn-outline" type="submit" name="do" value="edit">Back to edit</button>
        </div>
    </form>
</div>
