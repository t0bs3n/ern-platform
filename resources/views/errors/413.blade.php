@extends('layouts.site', ['title' => 'The file is too large'])

@php($teaching = request()->is('admin/teaching/*'))

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>The file is too large</h1>
                @if ($teaching)
                    <p>The file is too large. At most 25 MB.</p>
                @else
                    <p>The file is too large. Go back and choose a smaller file.</p>
                @endif
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        @if ($teaching)
            <a href="{{ url('/admin/teaching/library') }}" class="btn btn-primary">Back to the teaching library</a>
        @else
            <a href="{{ url('/') }}" class="btn btn-primary">Back to the start page</a>
        @endif
    </div>
@endsection
