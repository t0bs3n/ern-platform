@extends('layouts.site', ['nav' => '', 'title' => 'E-mails stopped'])

{{-- R6-07: the same page for the first and every later stop, for every member. Nothing here comes from the member or the token. --}}
@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>You get no more e-mails for your saved searches.</h1>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-stack" style="max-width:38rem">
            <p>To choose again, sign in and open your <a href="{{ route('saved') }}">saved library</a>.</p>
        </div>
    </div>
@endsection
