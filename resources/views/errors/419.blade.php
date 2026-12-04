@extends('layouts.site', ['title' => 'This form has expired'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>This form has expired</h1>
                <p>The page was open for a long time, so the form can no longer be sent. Go back, reload the page and send it again.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <a href="{{ url('/') }}" class="btn btn-primary">Back to the home page</a>
    </div>
@endsection
