{{-- The article check (R2-18). Shown on the queue page; `$classifier` comes from ClassifierStatus::forAdmin(). The key is never shown. --}}
<section aria-labelledby="adm-classifier" style="margin-top:2rem">
    <h2 class="x-h2" id="adm-classifier">Article check</h2>
    <p class="x-small x-muted">Suggests "esports or not" and a topic for each found article. It sends only the title and the abstract. You still decide.</p>
    <p>{{ $classifier['enabled'] ? 'Article check: on' : 'Article check: off (no key configured)' }}</p>
    @if ($classifier['enabled'])
        <p class="x-small">Checks today: {{ $classifier['calls'] }} of {{ $classifier['limit'] }}</p>
        @if ($classifier['error'])
            <p class="x-small">Last problem: {{ $classifier['error'] }}</p>
        @endif
    @endif
</section>
