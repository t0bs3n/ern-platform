@extends('layouts.site', ['nav' => 'conferences', 'title' => 'Link not valid', 'formerr' => 'sent'])

{{-- The page of a link that does not work: unknown, renewed or deleted, all the same (R5-04). R5-06: the form "Send me my link again". --}}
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
            {{-- R5-38: the text of a post from the site itself, read-only. View data of this answer only. --}}
            @include('conferences.submit._your-text', ['abstract' => $abstract ?? null])
            <p>Questions? Write to {{ $team }}.</p>
            @include('submissions._link-form', ['heading' => 'Lost the link?', 'level' => 2])
            <div><a href="{{ route('conferences.index') }}" class="btn btn-outline">To the conferences</a></div>
        </div>
    </div>
@endsection
