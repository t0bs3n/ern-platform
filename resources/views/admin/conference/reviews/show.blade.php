@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => $submission->reference.' | My reviews | Admin area'])

{{-- R5-09. The page title holds the number, never the title. Only this reviewer's own review is here: no e-mail address, no days,
     no status, no other review, no decision. Every typed value goes through {{ }}. --}}
@php
    $paragraphs = fn (string $text) => array_map(fn (string $paragraph) => preg_split('/\R/u', $paragraph), preg_split('/\R\s*\R/u', trim($text)));
@endphp

@section('panel')
    <p style="margin:0"><a class="x-link" href="{{ route('admin.conference.reviews.index') }}">My reviews</a></p>

    <div class="x-card x-stack" style="gap:1rem">
        <div>
            <span class="x-item-meta">{{ $submission->reference }}</span>
            @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
        </div>
    </div>

    <div class="x-card x-stack" style="gap:1rem" id="review">
        <h2 class="x-card-h" style="margin:0">Your review</h2>
        @if ($canChange && $conflictRule !== '')
            <p style="margin:0">{{ $conflictRule }}</p>
        @endif
        <p style="margin:0">This abstract is confidential. Do not share it, and do not use its ideas or results before it is published.</p>

        @if ($canChange)
            <form method="post" action="{{ route('admin.conference.reviews.update', $review) }}" class="x-stack" style="gap:1rem">
                @csrf
                @method('PUT')
                <fieldset class="x-fieldset" id="f-recommendation" @error('recommendation') aria-describedby="f-recommendation-err" @enderror>
                    <legend>Your recommendation <span class="x-req" aria-hidden="true">*</span></legend>
                    @foreach (\App\Models\SubmissionReview::RECOMMENDATIONS as $value => $text)
                        <label class="x-check" for="f-recommendation-{{ $value }}"><input type="radio" id="f-recommendation-{{ $value }}" name="recommendation" value="{{ $value }}" @checked(old('recommendation', $review->recommendation) === $value)><span>{{ $text }}</span></label>
                    @endforeach
                    <x-field-error name="recommendation" id="f-recommendation" />
                </fieldset>
                <x-textarea name="comments" label="Your comments for the final editor" mark="required" rows="10" :value="old('comments', $review->comments)" help="The final editor and the conference team read them. The editor may pass them on to the authors, without your name." />
                <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Save the review</button></div>
            </form>
            <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.conference.reviews.conflict', $review) }}">I cannot review this: conflict of interest</a></p>
        @else
            <p style="margin:0">The final editor has decided. Your review can no longer be changed.</p>
            @if ($review->status === \App\Models\SubmissionReview::DONE)
                <p style="margin:0"><strong>Your recommendation:</strong> {{ \App\Models\SubmissionReview::RECOMMENDATIONS[$review->recommendation] ?? '' }}</p>
                @foreach ($paragraphs((string) $review->comments) as $lines)
                    <p style="margin:.25rem 0 0">@foreach ($lines as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
                @endforeach
            @endif
        @endif
    </div>
@endsection
