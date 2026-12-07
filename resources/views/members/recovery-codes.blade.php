@extends('layouts.site', ['nav' => 'members', 'title' => 'Your recovery codes'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Your recovery codes</h1>
                <p>Keep these codes somewhere safe. Each one works once.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack" style="max-width:28rem">
        @if (session('status'))
            <div class="x-card" role="status"><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
        @endif
        <div class="x-card">
            <p class="x-small">If you lose your phone, sign in with one of these codes instead of a code from the app. This page shows them only now.</p>
            <ul style="list-style:none;padding:0;margin:1rem 0">
                @foreach ($codes as $code)
                    <li><code>{{ $code }}</code></li>
                @endforeach
            </ul>
            <a class="btn btn-primary" href="{{ route('members.profile') }}">I have kept my codes</a>
        </div>
    </div>
@endsection
