{{-- The header and tabs of the database pages (R2-03, R2-07). --}}
<section class="hero-section x-short">
    <div class="container-ern">
        <div style="max-width:64rem">
            <h1>Esports Research Database</h1>
            <p>Journal articles, books and reports on esports.</p>
        </div>
    </div>
</section>
<div class="container-ern x-tabwrap">
    <nav class="x-tabs x-many" aria-label="Database">
        <a class="x-tab" href="{{ route('database.index') }}"{!! $tab === 'search' ? ' aria-current="page"' : '' !!}>Search</a>
        <a class="x-tab" href="{{ route('database.lists') }}"{!! $tab === 'lists' ? ' aria-current="page"' : '' !!}>Reading lists</a>
    </nav>
</div>
