@php
    use App\Conference\AbstractRecording;
    use App\Models\ConferenceAbstract;
    use App\Teaching\Recording;
    use App\Teaching\WithheldTalks;

    $zone = config('ern.event_timezone', 'Europe/Berlin');
    // After a refused save the page shows what was typed. A box the team unticked is not ticked again from the stored value.
    $typed = old('recording_form') !== null;
    $stored = Recording::fromStored($abstract->recording_provider, $abstract->recording_id);
    $storedUrl = $stored?->canonicalUrl();
    $soon = $typed ? old('recording_soon') === '1' : (bool) $abstract->recording_soon;
    $checked = $typed ? old('transcript_checked') === '1' : (bool) $abstract->transcript_checked;
    $agreed = $typed ? old('recording_agreed') === '1' : (bool) $abstract->recording_agreed;
    $source = $typed ? old('recording_agreed_source') : $abstract->recording_agreed_source;
    $day = $typed ? old('recording_agreed_on') : $abstract->recording_agreed_on?->format('Y-m-d');
    $recordedEarlier = ! $abstract->recording_agreed && ($abstract->recording_agreed_source !== null || $abstract->recording_agreed_on !== null);
    $history = $abstract->agreements()->orderByDesc('id')->get();
@endphp

@if ($abstract->isWithheld())
    <div class="x-card x-stack" id="recording" style="gap:.5rem;max-width:48rem">
        <h2 class="x-card-h" style="margin:0">Recording</h2>
        <p style="margin:0">{{ WithheldTalks::RECORDING_MESSAGE }}</p>
    </div>
@else
    <form class="x-card x-stack" id="recording" style="gap:1rem;max-width:48rem" method="POST" novalidate
        action="{{ route('admin.conference.abstracts.recording', [$conference, $abstract]) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="recording_form" value="1">
        <input type="hidden" name="recording_stamp" value="{{ AbstractRecording::fingerprint($abstract) }}">
        <fieldset class="x-fieldset">
            <legend>Recording</legend>
            <div>
                <x-field name="recording_url" label="Link to the recording" :value="$typed ? old('recording_url') : $storedUrl" autocomplete="off" />
                @if ($storedUrl)
                    <p class="x-small" style="margin:.25rem 0 0"><a class="x-link" href="{{ $storedUrl }}" target="_blank" rel="noopener noreferrer">Open the recording<span class="x-vh"> (opens in a new tab)</span></a></p>
                @endif
            </div>
            <x-field name="recording_minutes" label="Length in minutes" type="number" min="1" max="180" style="max-width:8rem" :value="$typed ? old('recording_minutes') : $abstract->recording_minutes" />
            <div>
                <label class="x-check" for="f-recording_soon"><input type="checkbox" id="f-recording_soon" name="recording_soon" value="1" @checked($soon) @error('recording_soon') aria-invalid="true" aria-describedby="f-recording_soon-err" @enderror><span>The recording is in preparation</span></label>
                <small class="x-muted">Only without a link. Visitors see it only when the presenters' agreement is recorded.</small>
                <x-field-error name="recording_soon" id="f-recording_soon" />
            </div>
        </fieldset>

        <fieldset class="x-fieldset">
            <legend>Transcript</legend>
            <x-textarea name="transcript" label="Transcript" mark="optional" rows="8" :value="$typed ? old('transcript') : $abstract->transcript" help="Paste WebVTT, SRT, or lines with a time and the text, for example 0:12 Welcome. Tags, settings and the repeated lines of automatic captions are removed." />
            <div>
                <label class="x-check" for="f-transcript_checked"><input type="checkbox" id="f-transcript_checked" name="transcript_checked" value="1" @checked($checked) @error('transcript_checked') aria-invalid="true" aria-describedby="f-transcript_checked-err" @enderror><span>A person has checked the transcript</span></label>
                <x-field-error name="transcript_checked" id="f-transcript_checked" />
            </div>
        </fieldset>

        <fieldset class="x-fieldset">
            <legend>The presenters' agreement</legend>
            <div>
                <label class="x-check" for="f-recording_agreed"><input type="checkbox" id="f-recording_agreed" name="recording_agreed" value="1" @checked($agreed) @error('recording_agreed') aria-invalid="true" aria-describedby="f-recording_agreed-err" @enderror><span>The presenters agreed that this recording is shown</span></label>
                <small class="x-muted">Without it, the abstract page shows no recording, no transcript and nothing about a video.</small>
                <x-field-error name="recording_agreed" id="f-recording_agreed" />
            </div>
            <fieldset class="x-fieldset" id="f-recording_agreed_source" @error('recording_agreed_source') aria-describedby="f-recording_agreed_source-err" @enderror>
                <legend>Where</legend>
                @foreach (ConferenceAbstract::AGREEMENT_SOURCES as $value => $text)
                    <label class="x-check" for="f-recording_agreed_source-{{ $value }}"><input type="radio" id="f-recording_agreed_source-{{ $value }}" name="recording_agreed_source" value="{{ $value }}" @checked($source === $value)><span>{{ $text }}</span></label>
                @endforeach
                <x-field-error name="recording_agreed_source" id="f-recording_agreed_source" />
            </fieldset>
            <x-field name="recording_agreed_on" label="Agreed on" type="date" style="max-width:12rem" :value="$day" help="Not in the future." />
            @if ($recordedEarlier)
                <p class="x-small x-muted" style="margin:0">Recorded earlier: {{ ConferenceAbstract::AGREEMENT_SOURCES[$abstract->recording_agreed_source] ?? 'place not recorded' }}, {{ $abstract->recording_agreed_on?->format('j F Y') ?? 'no date' }}. Kept as a record.</p>
            @endif
        </fieldset>

        <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Save the recording</button></div>

        @if ($history->isNotEmpty())
            <div class="x-stack" style="gap:.25rem">
                <h3 class="x-small" style="margin:0"><strong>Earlier agreements</strong></h3>
                <ul class="x-small x-muted" style="margin:0;padding-left:1.25rem">
                    @foreach ($history as $entry)
                        <li>{{ $entry->line($zone) }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </form>
@endif
