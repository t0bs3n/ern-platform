@extends('layouts.site', ['formerr' => 'confirmed', 'nav' => 'members', 'title' => 'Two-factor sign-in'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('members') }}">Member area</a></li><li><a href="{{ route('members.profile') }}">My details</a></li><li aria-current="page">Two-factor sign-in</li></ol></nav>
                <h1>Two-factor sign-in</h1>
                <p>With two-factor sign-in you type your password and then a six-digit code from an authenticator app on your phone. A stolen password alone is then not enough.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack" style="max-width:40rem">
        @if (session('status'))
            <div class="x-card" role="status"><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
        @endif

        @if ($state === 'off')
            <div class="x-card">
                <h2 class="x-card-h">Set up</h2>
                @if ($forced)
                    <p class="x-small">Admins must use two-factor sign-in. Set it up now. Until then, this is the only page you can open.</p>
                @endif
                <form method="POST" action="{{ route('two-factor.enable') }}">
                    @csrf
                    <div class="x-row x-between">
                        <button class="btn btn-primary" type="submit">Set up two-factor sign-in</button>
                        @if ($forced)
                            {{-- The sign-out button sits in its own form below: forms must not be nested. --}}
                        @else
                            <a class="x-link" href="{{ route('members.profile') }}">Back to My details</a>
                        @endif
                    </div>
                </form>
                @if ($forced)
                    <form method="POST" action="{{ route('logout') }}" style="margin-top:.75rem">
                        @csrf
                        <button class="btn btn-outline" type="submit">Sign out</button>
                    </form>
                @endif
            </div>
        @elseif ($state === 'started')
            <div class="x-card">
                <h2 class="x-card-h">1. Scan this code with your authenticator app.</h2>
                {{-- The SVG is drawn on the server from our own data (the member's key). It is the only unescaped output here. --}}
                <div role="img" aria-label="QR code for your authenticator app" style="max-width:12rem;margin:.75rem 0">{!! $qrSvg !!}</div>
                <p class="x-small">Or type this key into the app:</p>
                <p><code>{{ $key }}</code></p>
            </div>
            <form class="x-card" method="POST" action="{{ route('two-factor.confirm') }}" novalidate style="max-width:28rem">
                @csrf
                <h2 class="x-card-h">2. Enter the six-digit code that the app shows.</h2>
                <x-field name="code" label="Code" autocomplete="one-time-code" inputmode="numeric" maxlength="10" required />
                <button class="btn btn-primary" type="submit">Confirm</button>
            </form>
            <form class="x-card" method="POST" action="{{ route('two-factor.enable') }}" style="max-width:28rem">
                @csrf
                <p class="x-small x-muted">Use this if the code could not be scanned. You get a new code.</p>
                <button class="btn btn-outline" type="submit">Start again</button>
            </form>
        @else
            <div class="x-card">
                <h2 class="x-card-h">Two-factor sign-in is on</h2>
                <p class="x-small">Two-factor sign-in has been on since {{ $member->two_factor_confirmed_at->format('j F Y') }}.</p>
                <a class="x-link" href="{{ route('members.profile') }}">Back to My details</a>
            </div>
            <form class="x-card" method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}" style="max-width:28rem">
                @csrf
                <h2 class="x-card-h">Recovery codes</h2>
                <p class="x-small x-muted">Your old recovery codes stop working.</p>
                <button class="btn btn-outline" type="submit">Make new recovery codes</button>
            </form>
            <form class="x-card" method="POST" action="{{ route('two-factor.disable') }}" style="max-width:28rem">
                @csrf
                @method('DELETE')
                <h2 class="x-card-h">Switch off</h2>
                @if ($forced)
                    <p class="x-small x-muted">Admins must use two-factor sign-in. After switching it off you set it up again at once, for example on a new phone.</p>
                @endif
                <button class="btn btn-outline" type="submit">Switch off two-factor sign-in</button>
            </form>
        @endif
    </div>
@endsection
