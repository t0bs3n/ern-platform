@extends('layouts.site', ['title' => 'The file is too large'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>The file is too large</h1>
                <p>The file is too large. At most 25 MB.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <a href="{{ url('/admin/teaching/library') }}" class="btn btn-primary">Back to the teaching library</a>
    </div>
@endsection
