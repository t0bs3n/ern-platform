{{-- "Send me my link again" (R5-06). $heading: the heading text. $level: 2 or 3 (the heading level in its place). Posts to a fixed address, never to the
     address of the page: on the 404 page and the submitted page that address holds a token. Nothing typed is repeated. --}}
@php
    $level = ($level ?? 2) === 3 ? 'h3' : 'h2';
@endphp
<section class="x-card" aria-labelledby="link-title">
    <{{ $level }} id="link-title" class="x-card-h">{{ $heading }}</{{ $level }}>
    <p class="x-small" style="margin-bottom:.75rem">Enter your e-mail address below and we send it again. Links you received earlier then stop working.</p>
    <form method="post" action="{{ route('submissions.link.send') }}" class="x-stack" novalidate>
        @csrf
        <x-field name="email" id="f-link-email" label="E-mail address" type="email" placeholder="you@university.edu" autocomplete="email" />
        {{-- For spam robots only: people never see or fill this field. --}}
        <div class="x-hp" aria-hidden="true">
            <label for="f-link-website">Leave this field empty</label>
            <input id="f-link-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
        </div>
        <div><button class="btn btn-primary" type="submit">Send me my link again</button></div>
    </form>
</section>
