{{-- What the speaker stored (R3-23), read only. Accepting the changes into the unit is done in the teaching library (R3-24). The texts are the speaker's
     own words: only through {{ }} and shown with their line breaks. The file name the speaker's computer gave is not stored. --}}
@php
    use App\Teaching\SpeakerMaterials;
    use App\Teaching\UnitSlides;

    $states = SpeakerMaterials::states($proposal);
    $texts = ['reading' => $proposal->mat_reading, 'questions' => $proposal->mat_questions, 'activity' => $proposal->mat_activity];
    $sentOn = SpeakerMaterials::when($proposal->materials_sent_at ? \Carbon\CarbonImmutable::instance($proposal->materials_sent_at) : null, $zone);
    $acceptedOn = $proposal->materials_accepted_at?->setTimezone($zone)->format('j F Y');
@endphp
<div id="materials" class="x-stack" style="gap:.5rem">
    <h3 class="x-h4" style="margin:0">Materials from the speaker</h3>
    <p class="x-small" style="margin:0">{{ $proposal->materials_sent_at ? 'Sent for review '.$sentOn.'.' : 'Not sent for review yet.' }}@if ($acceptedOn) Accepted on {{ $acceptedOn }}.@endif</p>
    @foreach (SpeakerMaterials::ITEMS as $item => $label)
        @php($row = $states[$item])
        <div>
            <p class="x-small" style="margin:0;font-weight:600">{{ $label }}
                <span class="x-muted" style="font-weight:400">
                    @if ($row['state'] === 'missing')Missing
                    @elseif ($row['state'] === 'pending'){{ $item === 'slides' ? 'Uploaded' : 'Saved' }} {{ SpeakerMaterials::when($row['at'], $zone) }}, not yet sent for review
                    @elseif ($row['state'] === 'accepted')Accepted on {{ $acceptedOn }}
                    @else Sent for review
                    @endif
                </span>
            </p>
            @if ($item === 'slides')
                @if ($row['state'] !== 'missing')
                    <p class="x-small" style="margin:.25rem 0 0">{{ UnitSlides::LABELS[$proposal->slides_ext] ?? 'File' }}@if ($row['at']), uploaded {{ SpeakerMaterials::when($row['at'], $zone) }}@endif</p>
                    <div class="x-row" style="margin-top:.375rem">
                        <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.proposals.slides', $proposal) }}">Download to check</a>
                    </div>
                    <p class="x-small x-muted" style="margin:.375rem 0 0">Files are not checked for viruses. Open them only with up-to-date software.</p>
                @endif
            @elseif (filled($texts[$item]))
                <p class="x-small" style="margin:.25rem 0 0;white-space:pre-line">{{ $texts[$item] }}</p>
            @endif
        </div>
    @endforeach
</div>
