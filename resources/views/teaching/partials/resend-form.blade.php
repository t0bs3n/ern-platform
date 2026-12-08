{{-- "Send me my link again" (R3-16). Posts to a fixed address, never to the address of the page: on the 404 page that address holds a token. --}}
<section class="x-card" style="max-width:38rem" aria-labelledby="resend-title">
    <h2 id="resend-title">Lost your link?</h2>
    <p class="x-small">Enter the e-mail address you used for your proposal. We send you a new link. Links you received earlier then stop working.</p>
    <form method="post" action="{{ route('teaching.my-lectures.link') }}" class="x-stack" novalidate>
        @csrf
        <x-field name="email" id="f-resend-email" label="E-mail address" type="email" placeholder="you@university.edu" autocomplete="email" />
        {{-- For spam robots only: people never see or fill this field. --}}
        <div class="x-hp" aria-hidden="true">
            <label for="f-resend-website">Leave this field empty</label>
            <input id="f-resend-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
        </div>
        <div><button class="btn btn-primary" type="submit">Send me my link again</button></div>
    </form>
</section>
