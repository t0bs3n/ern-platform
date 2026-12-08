@extends('layouts.site', ['formerr' => 'signin', 'nav' => 'members', 'title' => 'Sign in'])

@section('content')
    <x-member-gate>
        <form class="x-card x-login" method="POST" action="{{ route('two-factor.login.store') }}" novalidate>
            @csrf
            <h2 class="x-card-h">Two-factor sign-in</h2>
            <p class="x-small">Open your authenticator app and enter the six-digit code for ERN.</p>
            @if ($recovery)
                <x-field name="recovery_code" label="Recovery code" autocomplete="off" help="Each recovery code works once." required />
            @else
                <x-field name="code" label="Code" autocomplete="one-time-code" inputmode="numeric" required />
            @endif
            <div class="x-row x-between">
                <button class="btn btn-primary" type="submit">Sign in</button>
                @if ($recovery)
                    <a class="x-link" href="{{ route('two-factor.login') }}">Use a code from the app instead</a>
                @else
                    <a class="x-link" href="{{ route('two-factor.login', ['recovery' => 1]) }}">Use a recovery code instead</a>
                @endif
            </div>
            <p class="x-small" style="margin:1rem 0 0"><a href="{{ route('login') }}">Back to sign-in</a></p>
        </form>
    </x-member-gate>
@endsection
