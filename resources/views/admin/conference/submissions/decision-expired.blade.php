@extends('layouts.site', ['title' => ($signedOut ?? false) ? 'Your sign-in ran out' : 'Your session ran out'])

{{-- R5-10. The 419 page of the decision form, for a post from the site itself. It shows only the feedback that was posted, as text
     to copy. No abstract, no title and nothing read from the database. --}}
@section('content')
    <div class="container-ern content-wrap x-stack">
        <h1 style="font-size:1.75rem">{{ ($signedOut ?? false) ? 'Your sign-in ran out' : 'Your session ran out' }}</h1>
        <p>{{ ($signedOut ?? false) ? 'Your sign-in ran out' : 'Your session ran out' }}, so the decision was not saved. Copy your feedback, sign in again and paste it into the form.</p>
        <label class="x-field" for="f-expired-feedback">
            <span>Your feedback</span>
            <textarea class="x-input" id="f-expired-feedback" rows="12" readonly>{{ $feedback }}</textarea>
        </label>
        <p><a href="{{ route('login') }}" class="btn btn-primary">Sign in</a></p>
    </div>
@endsection
