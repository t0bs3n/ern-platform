{{-- R5-08. Section "1. Reviews" of a submission. The team sees every review (docs/DECISIONS.md section 4). Names and comments only through {{ }}.
     "Reviewer <n>" is the position among the rows that were not handed back, for a finished review whose reviewer left. --}}
@php
    $number = 0;
    $openRows = $reviews->filter(fn ($row) => $row->status === \App\Models\SubmissionReview::OPEN);
    $form = $reviewsOpen && auth()->user()->can('assignReviewers', $submission);
@endphp
<h3 class="x-h4" id="reviews" style="margin-top:0">1. Reviews</h3>

@foreach ($reviews as $review)
    @php
        if ($review->status !== \App\Models\SubmissionReview::CONFLICT) {
            $number++;
        }
        $who = $review->reviewer?->full_name;
    @endphp
    <div style="margin-bottom:.75rem">
        @if ($review->status === \App\Models\SubmissionReview::CONFLICT)
            <p style="margin:0">{{ $who !== null ? $who : 'A reviewer' }} handed this review back: conflict of interest.</p>
        @elseif ($review->status === \App\Models\SubmissionReview::DONE)
            <p style="margin:0"><strong>{{ $who ?? 'Reviewer '.$number }}</strong> recommends: {{ \App\Models\SubmissionReview::RECOMMENDATIONS[$review->recommendation] ?? '' }}</p>
            @foreach ($paragraphs((string) $review->comments) as $lines)
                <p style="margin:.25rem 0 0">@foreach ($lines as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
            @endforeach
        @elseif ($review->isStale())
            <p style="margin:0">The reviewer left: choose another.</p>
        @else
            <p style="margin:0">{{ $who }} has been asked. The review is open.</p>
        @endif
    </div>
@endforeach

@if ($form)
    @if ($freePlaces > 0)
        @if ($reviewerPool->isEmpty())
            @if ($reviews->isEmpty())
                <p>No reviewer yet.</p>
            @endif
            <p>No member who holds the role "Reviewer" can be asked for this submission.</p>
        @else
            <form method="post" action="{{ route('admin.conference.submissions.reviewers.store', [$conference, $submission]) }}" class="x-stack" style="gap:.5rem">
                @csrf
                <fieldset class="x-fieldset" id="f-reviewers"@if ($errors->has('reviewers')) aria-describedby="r-reviewers-err"@endif>
                    <legend class="x-vh">Reviewers</legend>
                    @if ($errors->has('reviewers'))<p class="x-err" id="r-reviewers-err" style="margin-top:0">{{ $errors->first('reviewers') }}</p>@endif
                    <p style="margin-top:0">{{ $freePlaces === 1 ? 'Choose one more member who holds the role "Reviewer".' : 'No review yet. Choose one or two members who hold the role "Reviewer".' }}</p>
                    @foreach ($reviewerPool as $person)
                        <label class="x-check" for="r-reviewer-{{ $person->id }}"><input type="checkbox" id="r-reviewer-{{ $person->id }}" name="reviewers[]" value="{{ $person->id }}"><span>{{ $person->full_name }}@if (filled($person->institution)) <small class="x-muted">{{ $person->institution }}</small>@endif</span></label>
                    @endforeach
                </fieldset>
                <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Assign the reviewers</button></div>
            </form>
        @endif
        @can('administer')
            <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.members.index') }}">Make a member a reviewer</a></p>
        @endcan
    @endif

    @if ($openRows->isNotEmpty())
        <details class="x-details" style="margin-top:.75rem">
            <summary>Change the reviewers</summary>
            <div class="x-stack" style="gap:.5rem;margin-top:.5rem">
                @foreach ($openRows as $row)
                    <form method="post" action="{{ route('admin.conference.submissions.reviewers.destroy', [$conference, $submission, $row]) }}">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-outline x-btn-sm" type="submit">{{ $row->isStale() ? 'Remove this place' : 'Remove '.$row->reviewer?->full_name }}</button>
                    </form>
                @endforeach
            </div>
        </details>
    @endif
@elseif ($reviews->isEmpty())
    <p>No reviewer yet.</p>
@endif

<p class="x-small x-muted">Each reviewer writes comments and a recommendation. The final editor, one person for all submissions, decides.</p>
