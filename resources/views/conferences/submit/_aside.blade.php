{{-- The aside of the Submit tab (R5-03): the dates of the conference, shown with the form and after the deadline. R5-06: the card with "Send me my link again", never on the draft page ($onLink). --}}
<aside class="x-stack" style="gap:1rem">
    <div class="x-card">
        <h2 class="x-card-h">What happens next</h2>
        <ol class="x-steps">
            <li>You receive a confirmation by e-mail, with a link to your submission page.</li>
            <li>The Scientific Committee reviews every abstract.</li>
            @if ($conference->decisions_on)
                <li>Decisions go to the corresponding author on {{ $conference->decisions_on->format('j F Y') }}.</li>
            @endif
            @if ($conference->revisions_due_on)
                <li>Revised abstracts are due on {{ $conference->revisions_due_on->format('j F Y') }}.</li>
            @endif
            @if ($conference->register_by_on)
                <li>At least one author registers by {{ $conference->register_by_on->format('j F Y') }}.</li>
            @endif
        </ol>
    </div>
    <div class="x-card">
        <h2 class="x-card-h">No account needed</h2>
        <p class="x-small x-muted" style="margin:0">You submit with your e-mail address. Drafts and your submission page open through a link that we send you. Members who are signed in also find both in their overview.</p>
    </div>
    <div class="x-card">
        <h2 class="x-card-h">Panels and workshops</h2>
        <p class="x-small x-muted" style="margin:0">These are proposed with template B by e-mail to <strong>{{ config('ern.conference_email') }}</strong>, not with this form.</p>
    </div>
    @unless ($onLink ?? false)
        @include('submissions._link-form', ['heading' => 'Lost the link to your draft or submission?', 'level' => 2])
    @endunless
</aside>
