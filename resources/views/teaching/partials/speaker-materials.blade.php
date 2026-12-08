{{-- The speaker's teaching materials on "My lectures" (R3-23). Shown from "Scheduled" without an outcome. The slides are a
     file, the other three are texts of at most 3,000 characters (a deviation from the mockup, which uploads four files).
     On the private link the forms have no address of their own: they post to the page's own address, so the token appears
     in no link and no form. The file name the speaker's computer gave is never shown. Texts only through {{ }}. --}}
@php
    use App\Teaching\SpeakerMaterials;
    use App\Teaching\UnitSlides;

    $bag = 'materials'.$proposal->id;
    $states = SpeakerMaterials::states($proposal);
    $shares = (bool) $proposal->perm_slides_share;
    // After a validation error the typed texts of this card come back; otherwise the page shows what is stored.
    $retry = (int) session('materials_card') === (int) $proposal->id;
    $slideId = 'mat-'.$proposal->id.'-slides';
    $sentOn = $proposal->materials_sent_at?->copy()->setTimezone($zone);
    $acceptedOn = $proposal->materials_accepted_at?->copy()->setTimezone($zone)->format('j F Y');
    $fields = ['mat_reading' => 'reading', 'mat_questions' => 'questions', 'mat_activity' => 'activity'];
@endphp
<div id="materials-{{ $proposal->id }}" style="margin-top:1.25rem">
    <h3 style="font-size:1.0625rem;margin:0 0 .375rem">My teaching materials</h3>
    <x-field-error name="materials" :id="'mat-'.$proposal->id.'-note'" :target="$slideId" :bag="$bag" />
    <ul class="x-admlist">
        @foreach (SpeakerMaterials::ITEMS as $item => $label)
            @php
                $row = $states[$item];
                $when = SpeakerMaterials::when($row['at'], $zone);
                $kind = $item === 'slides' ? 'Uploaded' : 'Saved';
            @endphp
            <li><span>{{ $label }}
                <small class="x-muted">
                    @if ($row['state'] === 'missing')Missing
                    @elseif ($row['state'] === 'pending'){{ $kind }} {{ $when }}, not yet sent for review
                    @elseif ($row['state'] === 'accepted')Accepted on {{ $acceptedOn }}
                    @else Sent for review
                    @endif
                    @if ($item === 'slides' && $row['state'] !== 'missing') · {{ UnitSlides::LABELS[$proposal->slides_ext] ?? 'File' }}@endif
                </small></span></li>
        @endforeach
    </ul>

    <form method="POST" enctype="multipart/form-data" @unless ($own) action="{{ route('teaching.my-lectures.slides', $proposal->id) }}" @endunless class="x-form" style="margin-top:1rem" novalidate>
        @csrf
        @if ($own)<input type="hidden" name="do" value="slides">@endif
        @if ($shares)
            <label class="x-field" for="{{ $slideId }}">
                <span>Slides file</span>
                <input class="x-input" id="{{ $slideId }}" name="slides" type="file" accept=".pdf,.pptx,.odp" aria-describedby="{{ $slideId }}-help"@if ($errors->getBag($bag)->has('slides')) aria-invalid="true"@endif>
                <small id="{{ $slideId }}-help">PDF, PowerPoint (.pptx) or OpenDocument (.odp), at most 25 MB.</small>
            </label>
        @else
            <p class="x-small" style="margin:0">{{ SpeakerMaterials::SHARE_FIRST }}</p>
        @endif
        <x-field-error name="slides" :id="$slideId" :target="$slideId" :bag="$bag" />
        @if ($shares)
            <div><button class="btn btn-outline x-btn-sm" type="submit">{{ $states['slides']['state'] === 'missing' ? 'Upload' : 'Replace' }}</button></div>
        @endif
    </form>

    <form method="POST" @unless ($own) action="{{ route('teaching.my-lectures.texts', $proposal->id) }}" @endunless class="x-form" style="margin-top:1rem" novalidate>
        @csrf
        @if ($own)<input type="hidden" name="do" value="texts">@endif
        @foreach ($fields as $name => $item)
            <x-textarea :name="$name" :label="SpeakerMaterials::ITEMS[$item]" :id="'mat-'.$proposal->id.'-'.$item" :bag="$bag" rows="4" maxlength="3000"
                help="At most 3,000 characters." :value="$retry ? old($name) : $proposal->{$name}" />
        @endforeach
        <div><button class="btn btn-outline x-btn-sm" type="submit">Save the texts</button></div>
    </form>

    <form method="POST" @unless ($own) action="{{ route('teaching.my-lectures.send', $proposal->id) }}" @endunless class="x-row" style="margin-top:1rem">
        @csrf
        @if ($own)<input type="hidden" name="do" value="send">@endif
        <button class="btn btn-primary x-btn-sm" type="submit">Submit changes for review</button>
        @if ($sentOn)<span class="x-small x-muted">Last sent {{ $sentOn->format('j F Y') }}. The lecture team checks it before anything goes public.</span>@endif
    </form>
</div>
