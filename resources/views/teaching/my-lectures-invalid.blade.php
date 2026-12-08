@extends('layouts.site', ['nav' => 'teaching', 'title' => 'Link not valid'])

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
            <p>Write to the lecture team at <strong>{{ $team }}</strong>.</p>
            <div><a href="{{ route('teaching.propose') }}" class="btn btn-outline">Propose a lecture</a></div>
        </div>
    </div>
@endsection
