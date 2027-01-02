@php
    use App\Models\TeachingUnit;

    /** Needs $unit, $package (App\Teaching\Package::files) and $questionsText. */
    $isReady = $unit->status === TeachingUnit::READY;
    $rows = array_values(array_filter($package, fn ($f) => $f['listed']));
    $hasTranscript = collect($rows)->contains(fn ($f) => $f['name'] === 'transcript.txt');
@endphp
<section class="x-card x-subdetail x-anchor" id="materials" aria-labelledby="materials-h" style="margin:0 0 1.5rem">
    <h2 id="materials-h" style="margin:0 0 .75rem;font-size:1.125rem">Teaching materials</h2>
    @unless ($isReady)
        <p class="x-small"><strong>This unit is in preparation.</strong> {{ $hasTranscript ? 'The recording, the transcript and the reading list are ready.' : 'The recording and the reading list are ready.' }} The guide, the handout and the worksheet follow.</p>
    @endunless
    <ul class="x-admlist">
        @foreach ($rows as $file)
            <li class="x-fileline">
                <span>{{ $file['label'] }} <small class="x-muted">{{ $file['type'] }}</small></span>
                @if ($file['ready'])
                    <span class="x-row"><a class="x-link" href="{{ route('teaching.file', [$unit->slug, $file['name']]) }}">Download<span class="x-vh">: {{ $file['label'] }}</span></a></span>
                    @unless ($file['slides'])
                        <details class="x-details" style="flex-basis:100%">
                            <summary>Look inside<span class="x-vh">: {{ $file['label'] }}</span></summary>
                            <pre class="x-cite x-pre x-filetext" tabindex="0">{{ $file['text'] }}</pre>
                        </details>
                    @endunless
                @elseif ($file['name'] !== 'slides.md')
                    <span class="x-small x-muted">In preparation</span>
                @endif
            </li>
        @endforeach
    </ul>
    <div class="x-row" style="margin-top:1rem">
        @if ($isReady)
            <a href="{{ route('teaching.package', $unit->slug) }}" class="btn btn-primary x-btn-sm">Download the whole package</a>
        @endif
        <button type="button" class="btn btn-outline x-btn-sm" data-copy="unit-questions" data-copied="Questions and prompts are copied." data-blocked="Copying is blocked here. Select the questions and copy them." hidden>Copy questions and prompts</button>
        <button type="button" class="btn btn-outline x-btn-sm" data-copy="unit-link" data-copied="The link is copied." data-blocked="Copying is blocked here." hidden>Copy the link for students</button>
    </div>
    <span id="unit-link" hidden>{{ route('teaching.show', $unit->slug) }}</span>
    <details class="x-details" style="margin-top:.75rem">
        <summary>Questions and prompts as text</summary>
        <pre id="unit-questions" class="x-cite x-pre x-filetext" tabindex="0">{{ $questionsText }}</pre>
    </details>
    <p class="x-small x-muted" style="margin:.75rem 0 0">Links and downloads are all you need.</p>
</section>
