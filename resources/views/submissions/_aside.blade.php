{{-- The aside of a submitted abstract (R5-05). R5-06: the card "Lost the link?" with its form, unless $withLinkForm is false (R5-12: the page of the revision form, as for a draft). --}}
<aside class="x-stack" style="gap:1rem">
    <div class="x-card">
        <h3>Questions?</h3>
        <p class="x-small" style="margin:0">Write to <strong>{{ config('ern.conference_email') }}</strong> and name your reference number <strong>{{ $submission->reference }}</strong>.</p>
    </div>
    @if (($withLinkForm ?? true) && ! ($mine ?? false))
        @include('submissions._link-form', ['heading' => 'Lost the link?', 'level' => 3])
    @endif
</aside>
