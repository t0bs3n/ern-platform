@extends('layouts.site', ['nav' => 'conferences', 'title' => 'Lost the link?', 'formerr' => 'sent', 'description' => 'Get a new link to your abstract or draft by e-mail.'])

{{-- The landing page of "Send me my link again" (R5-06): the answer of every post comes back here, through a redirect to a fixed address. --}}
@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('conferences.index') }}">Conferences</a></li><li aria-current="page">Lost the link?</li></ol></nav>
                <h1>Lost the link?</h1>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-stack" style="max-width:38rem">
            @if (session('status'))
                <div class="x-card" role="status"><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
            @endif
            @include('submissions._link-form', ['heading' => 'Your e-mail address', 'level' => 2])
        </div>
    </div>
@endsection
