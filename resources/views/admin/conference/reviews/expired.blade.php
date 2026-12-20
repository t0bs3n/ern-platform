@extends('layouts.site', ['title' => ($signedOut ?? false) ? 'Your sign-in ran out' : 'Your session ran out'])

{{-- R5-09. The 419 page of the review form, for a post from the site itself. It shows only the comments that were posted, as text
     to copy. No abstract, no title and nothing read from the database. --}}
@section('content')
    <div class="container-ern content-wrap x-stack">
        <h1 style="font-size:1.75rem">{{ ($signedOut ?? false) ? 'Your sign-in ran out' : 'Your session ran out' }}</h1>
        <p>{{ ($signedOut ?? false) ? 'Your sign-in ran out' : 'Your session ran out' }}, so the review was not saved. Copy your comments, sign in again and paste them into the form.</p>
        <label class="x-field" for="f-expired-comments">
            <span>Your comments</span>
            <textarea class="x-input" id="f-expired-comments" rows="12" readonly>{{ $comments }}</textarea>
        </label>
        <p><a href="{{ route('login') }}" class="btn btn-primary">Sign in</a></p>
    </div>
@endsection
