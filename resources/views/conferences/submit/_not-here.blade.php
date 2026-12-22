{{-- R1-64: a conference that does not take submissions on this site. The call is over, or it has not opened here yet. No link to the old form. --}}
<div class="x-card x-notice" role="status">
    <x-icon name="clock" />
    <div>
        @if ($window->callIsOver())
            <strong>The call is closed.</strong>
            <p class="x-small" style="margin:.125rem 0 0">Submissions for {{ $conference->name }} closed on {{ $window->deadlineText() }}.</p>
        @else
            <strong>Submissions are not open here at the moment.</strong>
            <p class="x-small" style="margin:.125rem 0 0">The <a class="x-link" href="{{ route('conferences.show', [$conference, 'call']) }}">Call for Abstracts</a> says when and how you can submit.</p>
        @endif
        <p class="x-small" style="margin:.5rem 0 0">Questions, also about an abstract that you sent already: write to <a href="mailto:{{ config('ern.conference_email') }}"><strong>{{ config('ern.conference_email') }}</strong></a>.</p>
    </div>
</div>
