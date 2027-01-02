@extends('layouts.site', ['nav' => '', 'title' => 'Stop e-mails'])

{{-- R6-07: the page behind the stop link of a saved-search e-mail. It names no member, address or search, and the token is not printed:
     the form has no action, so it posts to this same address. No @csrf: the route has no session (the one exception of docs/DECISIONS.md section 4). --}}
@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Stop the e-mails for your saved searches?</h1>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap">
        <div class="x-stack" style="max-width:38rem">
            <p>If you press the button, you get no more e-mails about new entries for any of your saved searches. Your searches stay in your library.</p>
            <form method="POST">
                <button type="submit" class="btn btn-primary">Stop these e-mails</button>
            </form>
        </div>
    </div>
@endsection
