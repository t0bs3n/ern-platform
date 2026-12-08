{{-- The speaker's three texts after "Accept the changes" (R3-24). They are the speaker's own words: only through {{ }},
     shown with their line breaks. They live in the draft under their own key and are never copied to a public field:
     publishing clears the draft and with it this box. The team works them into the draft by hand. --}}
@php
    use App\Teaching\SpeakerMaterials;
    use App\Teaching\UnitDraft;

    $acceptedOn = $fromSpeaker['accepted_at']->setTimezone(UnitDraft::TIMEZONE)->format('j F Y');
    $texts = ['reading' => $fromSpeaker['reading'], 'questions' => $fromSpeaker['questions'], 'activity' => $fromSpeaker['activity']];
@endphp
<div class="x-card x-stack" id="from-speaker" style="gap:.75rem;max-width:44rem">
    <h2 class="x-card-h" style="margin:0">From the speaker</h2>
    <p class="x-small" style="margin:0">Accepted on {{ $acceptedOn }}. Work these into the draft by hand. Nothing here goes public by itself.</p>
    @foreach ($texts as $item => $text)
        <div>
            <p class="x-small" style="margin:0;font-weight:600">{{ SpeakerMaterials::ITEMS[$item] }}</p>
            @if ($text !== null)
                <p class="x-small" style="margin:.25rem 0 0;white-space:pre-line">{{ $text }}</p>
            @else
                <p class="x-small x-muted" style="margin:.25rem 0 0">None sent.</p>
            @endif
        </div>
    @endforeach
</div>
