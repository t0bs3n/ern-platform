@extends('layouts.site', ['title' => 'This address only takes a form'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>This address only takes a form</h1>
                <p>The browser asked for a page that exists only after a form was sent. Nothing was changed. Open the page with the form again.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <a href="{{ url('/') }}" class="btn btn-primary">Back to the home page</a>
    </div>
@endsection
