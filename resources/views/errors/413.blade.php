@extends('layouts.site', ['title' => 'The file is too large'])

@php
    $teaching = request()->is('admin/teaching/*');
    // A speaker's upload (R3-23). No link on this page: the address may hold a private token, and a link back would carry it.
    $speaker = request()->is('teaching/my-lectures', 'teaching/my-lectures/*');
@endphp

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>The file is too large</h1>
                @if ($teaching || $speaker)
                    <p>The file is too large. At most 25 MB.</p>
                @else
                    <p>The file is too large. Go back and choose a smaller file.</p>
                @endif
                @if ($speaker)
                    <p>Go back to My lectures with the back button of your browser and choose a smaller file.</p>
                @endif
            </div>
        </div>
    </section>
    @unless ($speaker)
        <div class="container-ern content-wrap">
            @if ($teaching)
                <a href="{{ url('/admin/teaching/library') }}" class="btn btn-primary">Back to the teaching library</a>
            @else
                <a href="{{ url('/') }}" class="btn btn-primary">Back to the start page</a>
            @endif
        </div>
    @endunless
@endsection
