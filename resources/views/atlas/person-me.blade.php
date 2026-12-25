@extends('layouts.site', ['nav' => 'atlas', 'title' => 'Is this your page?'])

@section('content')
    <div class="container-ern content-wrap x-stack x-atlas-part" style="max-width:48rem">
        <div>
            <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('atlas') }}">Atlas</a></li><li><a href="{{ route('atlas.people') }}">Who studies it?</a></li><li><a href="{{ route('atlas.person', $person->slug) }}">{{ $person->name }}</a></li><li aria-current="page">This is me</li></ol></nav>
            <h1>Is this your page?</h1>
            <p><strong>{{ $person->name }}</strong>@if (filled($person->institution)), {{ $person->institution }}@endif, {{ number_format($works) }} works</p>
        </div>
        @if ($listed)
            <div class="x-card">
                <ul class="x-small">
                    <li>Signed-in members will see a link from this page to your researcher page. Guests and search engines do not see it.</li>
                    <li>Nothing from your account goes into the atlas.</li>
                    <li>You can be linked to one page. You can remove the link at any time under My details.</li>
                    <li>Choose only your own page. Are works of somebody else listed here? <a class="x-u" href="{{ route('atlas.report', ['person' => $person->slug]) }}">Report a problem</a> first.</li>
                    <li>You do not want to be in the atlas at all? <a class="x-u" href="{{ route('atlas.report', ['person' => $person->slug, 'about' => 'objection']) }}">I do not want to be listed</a>.</li>
                </ul>
                <form method="POST" action="{{ route('atlas.person.me.store', $person->slug) }}">
                    @csrf
                    <div class="x-row">
                        <button class="btn btn-primary" type="submit">This is me</button>
                        <a class="btn btn-outline" href="{{ route('atlas.person', $person->slug) }}">Cancel</a>
                    </div>
                </form>
            </div>
        @else
            <div class="x-card">
                <p>{{ \App\Members\AtlasLink::NOT_LISTED }}</p>
                <a class="btn btn-primary" href="{{ route('members.profile') }}">Go to My details</a>
            </div>
        @endif
    </div>
@endsection
