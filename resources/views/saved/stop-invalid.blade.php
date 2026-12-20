@extends('layouts.site', ['nav' => '', 'title' => 'Link not valid'])

{{-- R6-07: unknown, old, deleted and ended all give this page, for GET and POST alike. --}}
@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>This link does not work anymore.</h1>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-stack" style="max-width:38rem">
            <p>To stop the e-mails, sign in and choose "No e-mail" for each search in your <a href="{{ route('saved') }}">saved library</a>.</p>
        </div>
    </div>
@endsection
