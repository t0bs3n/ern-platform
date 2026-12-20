@extends('layouts.site', ['nav' => 'conferences', 'title' => 'My submission', 'formerr' => 'sent'])

{{-- R5-16: the 419 of the member's page of a submission after the session ran out. Built from the post alone: nothing stored is shown,
     nothing is kept. $abstract is the posted text for the read-only card, or null when nothing was typed. --}}
@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>My submission</h1>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-stack" style="max-width:48rem">
            <div class="x-card x-notice" role="status"><x-icon name="clock" /><div><strong>You were signed out because the page was open for a long time.</strong></div></div>
            @if (($abstract ?? null) !== null)
                <div class="x-card">
                    <p class="x-small x-muted" style="margin-bottom:.75rem">Your text is still here, so that you can copy it. Nothing was stored.</p>
                    @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
                </div>
            @endif
            <div><a href="{{ route('login') }}" class="btn btn-primary">Sign in</a></div>
        </div>
    </div>
@endsection
