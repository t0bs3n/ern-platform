{{-- The form of the Submit tab (R5-03) and of the page of a draft (R5-04). $typed holds the typed values; $errors the refusals of this answer.
     $action: the address to post to, or null on the page of a draft (no `action`: the form posts to the address it came from, so the token is
     never in the page). $onLink: the page of a draft. $contact: fields (the Submit tab), account (name and address as text), stored (a guest
     draft: the address as text), revision (R5-12: both as text, they cannot be changed here). $revision: the revision form of a `revising` submission
     (R5-12): the due date line, no draft button, "Preview the revision". $revisionDue: its due day. $savedLine: "Draft, last saved at ...". --}}
@php
    $onLink = $onLink ?? false;
    $revision = $revision ?? false;
    $contact = $contact ?? ($member ? 'account' : 'fields');
    $savedLine = $savedLine ?? null;
    $over = $words > $limit;
    $lengths = ['title' => \App\Models\Submission::TITLE, 'name' => \App\Conference\SubmissionForm::NAME, 'email' => \App\Conference\SubmissionForm::EMAIL, 'affiliation' => \App\Models\Submission::AFFILIATION, 'coauthors' => \App\Models\Submission::COAUTHORS, 'section' => \App\Models\Submission::SECTION_TEXT, 'keywords' => \App\Models\Submission::KEYWORDS];
    $dayError = $errors->getBag('default')->first('sub_days');
    // The first refused field gets the focus (the boxes and the count line are no field components).
    $first = $errors->getBag('default')->keys()[0] ?? null;
@endphp
<form class="x-card x-form" method="POST" @if ($action !== null) action="{{ $action }}" @endif novalidate data-submit-form>
    @csrf
    <p class="x-small x-muted" style="margin:0">{{ $revision ? 'The revised abstract is due on '.($revisionDue?->format('j F Y') ?? '').'.' : 'Abstracts are due on '.$window->deadlineText().'.' }} Fields marked with <span class="x-req">*</span> are required.@if ($savedLine) <strong id="sub-savedat">{{ $savedLine }}</strong>@endif</p>

    <h2 class="x-formhead">1. Your contribution</h2>
    <x-field name="sub_title" label="Title" mark="required" :value="$typed['sub_title']" maxlength="{{ $lengths['title'] }}" />
    <div class="x-two">
        <x-select name="sub_format" label="Preferred format" mark="required" :options="\App\Conference\SubmissionWindow::FORMATS" :value="$typed['sub_format']" />
        <x-select name="sub_strand" label="Strand" mark="required" :options="$strands" :value="$typed['sub_strand']" help="If none fits, choose the closest one." />
    </div>

    <h2 class="x-formhead">2. Authors</h2>
    @if ($contact === 'revision')
        <p style="margin:0"><strong>{{ $typed['sub_name'] }}</strong><br>{{ $typed['sub_email'] }}</p>
        <p class="x-small" style="margin:0">To change the name or the e-mail address, write to {{ config('ern.conference_email') }} and name your reference number.</p>
    @elseif ($contact === 'account')
        <p class="x-small" style="margin:0">We use the name and e-mail address of your account.</p>
        <p style="margin:0"><strong>{{ $typed['sub_name'] }}</strong><br>{{ $typed['sub_email'] }}</p>
    @elseif ($contact === 'stored')
        <p class="x-small" style="margin:0">E-mail address: <strong>{{ $typed['sub_email'] }}</strong>. To change it, write to {{ config('ern.conference_email') }}.</p>
        <x-field name="sub_name" label="Corresponding author" mark="required" :value="$typed['sub_name']" autocomplete="name" maxlength="{{ $lengths['name'] }}" />
    @else
        <div class="x-two">
            <x-field name="sub_name" label="Corresponding author" mark="required" :value="$typed['sub_name']" autocomplete="name" maxlength="{{ $lengths['name'] }}" />
            <x-field name="sub_email" label="E-mail address" mark="required" type="email" :value="$typed['sub_email']" placeholder="you@university.edu" autocomplete="email" maxlength="{{ $lengths['email'] }}" help="Drafts, the confirmation and the decision go to this address." />
        </div>
    @endif
    <x-field name="sub_affiliation" label="University or organization" mark="required" :value="$typed['sub_affiliation']" autocomplete="organization" maxlength="{{ $lengths['affiliation'] }}" />
    <x-textarea name="sub_coauthors" label="Co-authors" rows="2" :value="$typed['sub_coauthors']" help="One per line: name, university or organization." maxlength="{{ $lengths['coauthors'] }}" />

    <h2 class="x-formhead">3. Abstract</h2>
    <p class="x-small x-muted" style="margin:0">Six headings, at most {{ $limit }} words in total, including references. In English.</p>
    @foreach (\App\Conference\SubmissionWindow::HEADINGS as $n => $heading)
        <x-textarea name="sub_s{{ $n }}" :label="$heading" mark="required" rows="3" :value="$typed['sub_s'.$n]" maxlength="{{ $lengths['section'] }}" data-input="subw" />
    @endforeach
    <x-textarea name="sub_references" label="References" rows="3" :value="$typed['sub_references']" help="APA 7th edition. They count towards the {{ $limit }} words." data-input="subw" />
    <div>
        <p class="x-small{{ $over ? ' x-over' : '' }}" id="sub-count" aria-live="polite" data-limit="{{ $limit }}" tabindex="-1" style="margin:0"><strong>{{ $words }}</strong> of {{ $limit }} words{{ $over ? ', '.($words - $limit).' too many' : '' }}</p>
        <x-field-error name="sub_words" id="sub-count" />
    </div>
    <x-field name="sub_keywords" label="Keywords" mark="required" :value="$typed['sub_keywords']" help="Three to five, separated by commas." maxlength="{{ $lengths['keywords'] }}" />

    <h2 class="x-formhead">4. Presenting</h2>
    @if ($days !== [])
        <fieldset class="x-fieldset" id="f-sub_days" @if ($dayError) aria-describedby="f-sub_days-err" @endif>
            <legend>Days on which you cannot present <small>(optional)</small></legend>
            @foreach ($days as $date => $label)
                <label class="x-check" for="f-sub_days-{{ $loop->index }}">
                    <input type="checkbox" id="f-sub_days-{{ $loop->index }}" name="sub_days[]" value="{{ $date }}" @checked(in_array($date, $typed['sub_days'], true))>
                    <span>{{ $label }}</span>
                </label>
            @endforeach
            <x-field-error name="sub_days" id="f-sub_days" />
        </fieldset>
    @endif
    <div>
        <label class="x-check" for="f-sub_registration">
            <input type="checkbox" id="f-sub_registration" name="sub_registration" value="1" @checked($typed['sub_registration'] === '1') aria-required="true" @error('sub_registration') aria-invalid="true" aria-describedby="f-sub_registration-err" @if ($first === 'sub_registration') autofocus @endif @enderror>
            <span>If the abstract is accepted, at least one author registers for the conference. <span class="x-req" aria-hidden="true">*</span></span>
        </label>
        <x-field-error name="sub_registration" id="f-sub_registration" />
    </div>
    <div>
        <label class="x-check" for="f-sub_agreed">
            <input type="checkbox" id="f-sub_agreed" name="sub_agreed" value="1" @checked($typed['sub_agreed'] === '1') aria-required="true" @error('sub_agreed') aria-invalid="true" aria-describedby="f-sub_agreed-err" @if ($first === 'sub_agreed') autofocus @endif @enderror>
            <span>My co-authors agree to this submission. If it is accepted, the abstract with the names and institutions of all authors is published in the Book of Abstracts and on this site. <span class="x-req" aria-hidden="true">*</span></span>
        </label>
        <x-field-error name="sub_agreed" id="f-sub_agreed" />
    </div>

    @unless ($onLink)
        {{-- For spam robots only: people never see or fill this field. --}}
        <div class="x-hp" aria-hidden="true">
            <label for="f-website">Leave this field empty</label>
            <input id="f-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
        </div>
    @endunless

    <div class="x-row">
        @if ($revision)
            <button class="btn btn-primary" type="submit" name="do" value="revision-preview">Preview the revision</button>
        @else
            <button class="btn btn-primary" type="submit" name="do" value="preview">Preview and submit</button>
            <button class="btn btn-outline" type="submit" name="do" value="draft">{{ $onLink ? 'Save the draft' : 'Save as a draft' }}</button>
        @endif
    </div>
    @if ($onLink && ! $revision)
        {{-- R5-39: "Delete this draft" leads to a confirmation step; nothing is deleted by this button. --}}
        <p style="margin:1rem 0 0"><button class="x-link" type="submit" name="do" value="delete">Delete this draft</button></p>
    @endif
</form>
