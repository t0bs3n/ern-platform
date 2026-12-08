{{-- The nightly search for new articles (R2-16): one block per source. Shown on the queue page (R2-17); `$sources` comes from SearchStatus::all(). --}}
<section aria-labelledby="adm-search" style="margin-top:2rem">
    <h2 class="x-h2" id="adm-search">Search for new articles</h2>
    <p class="x-small x-muted">Every night at 04:00 UTC, Crossref, OpenAlex and PubMed are searched for new esports articles. Nothing appears in the database before the Database Lead publishes it.</p>
    <ul class="x-list">
        @foreach ($sources as $source)
            <li class="x-item">
                <h3 class="x-item-title" style="font-size:.9375rem">{{ $source['name'] }}</h3>
                @unless ($source['configured'])
                    <p class="x-small x-muted">The search is off until the contact address for the public sources is set in the server's settings.</p>
                @endunless
                <dl class="x-small">
                    <dt>Last success</dt>
                    <dd>{{ $source['lastSuccess'] ? $source['lastSuccess']->setTimezone('UTC')->format('j F Y, H:i').' UTC' : 'Never' }}</dd>
                    <dt>Found in the last run</dt>
                    <dd>{{ $source['found'] === null ? 'Nothing yet' : $source['found'] }}</dd>
                    <dt>Last error</dt>
                    <dd>{{ $source['error'] ?? 'None' }}</dd>
                </dl>
            </li>
        @endforeach
    </ul>
</section>
