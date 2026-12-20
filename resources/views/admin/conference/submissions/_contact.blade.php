{{-- R5-13. Section "Corresponding author": only for the conference team and admins (the policy `changeContact`; hiding it is not the
     check, every route checks again). The only place where the author's e-mail address is shown (decided by Tobi on 15 December 2026):
     inside this form, never in the list, never searchable, never for a final editor without the team role. No token or hash of it. --}}
<div class="x-stack" id="contact" style="gap:.75rem;max-width:30rem">
    <h3 class="x-h4" style="margin:0">Corresponding author</h3>
    @if ($errors->has('contact') || $errors->has('link'))
        <p class="x-err" role="alert" style="margin:0">{{ $errors->first('contact') ?: $errors->first('link') }}</p>
    @endif
    <form method="POST" action="{{ route('admin.conference.submissions.link', [$conference, $submission]) }}">
        @csrf
        <p class="x-small x-muted" style="margin:0 0 .5rem">The old link stops working and the author gets the new one by e-mail.</p>
        <button class="btn btn-outline x-btn-sm" type="submit">Make a new private link</button>
    </form>
    <form class="x-stack" style="gap:.75rem" method="POST" novalidate action="{{ route('admin.conference.submissions.contact', [$conference, $submission]) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="contact_hash" value="{{ $contactHash }}">
        <label class="x-field" for="f-name">
            <span>Corresponding author</span>
            <input class="x-input" id="f-name" name="name" type="text" maxlength="{{ \App\Conference\SubmissionForm::NAME }}"@if ($errors->has('name')) aria-invalid="true" aria-describedby="f-name-err" autofocus @endif value="{{ is_scalar(old('name')) ? old('name') : $submission->author_name }}">
            @if ($errors->has('name'))<span class="x-err" id="f-name-err">{{ $errors->first('name') }}</span>@endif
        </label>
        <label class="x-field" for="f-email">
            <span>E-mail address</span>
            <input class="x-input" id="f-email" name="email" type="email" maxlength="255"@if ($errors->has('email')) aria-invalid="true" autofocus @endif value="{{ is_scalar(old('email')) ? old('email') : $contactEmail }}" aria-describedby="f-email-help{{ $errors->has('email') ? ' f-email-err' : '' }}">
            <small id="f-email-help">A new address gets a new private link. The old address gets a notice.</small>
            @if ($errors->has('email'))<span class="x-err" id="f-email-err">{{ $errors->first('email') }}</span>@endif
        </label>
        <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Change name or e-mail address</button></div>
    </form>
</div>
