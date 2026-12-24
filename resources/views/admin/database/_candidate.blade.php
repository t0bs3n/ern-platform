{{-- One found article (R2-17): what the search brought, as outside text. Everything is escaped; the abstract is plain text, never Markdown. --}}
@php
    $knownTopic = isset(\App\Atlas\Topics::EARLIER[$candidate->suggested_topic ?? '']);
    $publisher = $candidate->publisherUrl();
@endphp
<div class="x-item-main">
    <span class="x-item-meta">{{ trim(explode(',', $candidate->venue)[0]) }} · {{ $candidate->year }}</span>
    <span class="x-item-title">{{ $candidate->title }}</span>
    <span class="x-item-by">{{ $candidate->authors }}</span>
    <span class="x-small x-muted">From {{ $candidate->sourceLabel() }}@if ($publisher) · <a href="{{ $publisher }}" rel="noopener noreferrer">Open at the publisher</a>@endif</span>
    @if ($candidate->esports === true)
        <span class="x-small">Suggested: esports{{ $knownTopic ? ', '.$candidate->suggested_topic.' (earlier topic)' : '' }}</span>
    @elseif ($candidate->esports === false)
        <span class="x-small">Suggested: probably not esports @if ($candidate->classifier_note)<span class="x-muted">{{ $candidate->classifier_note }}</span>@endif</span>
    @endif
    @if ($candidate->abstract)
        <details class="x-small"><summary>Abstract</summary><p style="white-space:pre-line">{{ $candidate->abstract }}</p></details>
    @endif
</div>
