{{-- The one line about saving without an account (R2-11). Once per page, guests only. The script shows it when it offers the Save buttons. --}}
@unless (auth()->check())
    <p class="x-small x-muted" id="browser-note" data-browser-note hidden><x-icon name="save" class="x-ic-sm" /> Saving keeps publications in this browser only.</p>
@endunless
