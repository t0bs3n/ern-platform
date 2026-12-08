@extends('layouts.site', ['formerr' => 'confirmed', 'nav' => 'members', 'title' => 'Confirm your password'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Confirm your password</h1>
                <p>Enter your password again before you go on.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-stack" style="max-width:28rem">
            @if (session('status'))
                <div class="x-card" role="status"><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
            @endif
            <form class="x-card x-login" method="POST" action="{{ route('password.confirm.store') }}" novalidate>
                @csrf
                <x-field name="password" label="Password" type="password" autocomplete="current-password" required />
                <div class="x-row x-between">
                    <button class="btn btn-primary" type="submit">Confirm</button>
                    <a class="x-link" href="{{ route('members') }}">Back to the member area</a>
                </div>
            </form>
        </div>
    </div>
@endsection
