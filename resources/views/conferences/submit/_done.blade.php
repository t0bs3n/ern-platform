{{-- "Thank you, your abstract is submitted" (R5-03), on the Submit tab and on the page of a draft that was just submitted (R5-04). $done: title, format, strand, reference (null for a robot), email. $revision (R5-12): the card of a revision. --}}
@php $revision = $revision ?? false; @endphp
<div class="x-card" role="status">
    <div class="x-success">
        <x-icon name="check" />
        <div>
            <h2 class="x-card-h">{{ $revision ? 'Thank you, your revision is received' : 'Thank you, your abstract is submitted' }}</h2>
            <p style="margin-bottom:.5rem"><strong>{{ $done['title'] }}</strong></p>
            <p class="x-small x-muted" style="margin:0">{{ $done['format'] }} · {{ $done['strand'] }}@if ($done['reference'] !== null) · Reference number {{ $done['reference'] }}@endif</p>
        </div>
    </div>
    @if ($revision)
        <p class="x-small" style="margin:1rem 0 .75rem">We sent a confirmation to <strong>{{ $done['email'] }}</strong>. {{ ($mine ?? false) ? 'Your submission page is in your member area.' : 'Your submission page keeps the same link.' }}</p>
        {{-- A GET form without `action`: it opens the address of this page, so the token is not in the page. --}}
        <form method="GET"><button class="btn btn-primary x-btn-sm" type="submit">Open my submission page</button></form>
    @elseif ($mine ?? false)
        <p class="x-small" style="margin:1rem 0 0">We sent a confirmation to <strong>{{ $done['email'] }}</strong>. Your submission page is in your member area.</p>
    @else
        <p class="x-small" style="margin:1rem 0 0">We sent a confirmation to <strong>{{ $done['email'] }}</strong>. It holds the link to your submission page, where you follow the review.</p>
    @endif
</div>
