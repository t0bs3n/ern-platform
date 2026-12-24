@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Hand back '.$submission->reference.' | My reviews | Admin area'])

{{-- R5-09. The confirmation page: a GET changes nothing. No reason is asked. --}}
@section('panel')
    <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
        <h2 class="x-card-h" style="margin:0">Hand this review back?</h2>
        @if ($canChange)
            <p style="margin:0">The conference team chooses someone else. You are not asked for a reason. Afterward you no longer see this submission, in any role.</p>
            <form class="x-row" method="POST" action="{{ route('admin.conference.reviews.conflict.store', $review) }}">
                @csrf
                <button class="btn btn-primary x-btn-sm" type="submit">Hand back the review</button>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.reviews.show', $review) }}">Cancel</a>
            </form>
        @else
            <p style="margin:0">The final editor has decided. Your review can no longer be changed.</p>
            <p style="margin:0"><a class="x-link" href="{{ route('admin.conference.reviews.show', $review) }}">Back to the review</a></p>
        @endif
    </div>
@endsection
