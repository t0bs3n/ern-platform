{{-- The content of a plain error page: heading, one sentence and the way home. Nothing in here may read the database. --}}
<section class="hero-section x-short">
    <div class="container-ern">
        <div style="max-width:64rem">
            <h1>{{ $heading }}</h1>
            <p>{{ $text }}</p>
        </div>
    </div>
</section>
<div class="container-ern content-wrap">
    <a href="{{ url('/') }}" class="btn btn-primary">Back to the home page</a>
</div>
