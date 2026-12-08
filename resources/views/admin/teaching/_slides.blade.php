{{-- The speaker's slides (R3-05): in the draft, published with the unit. Their own forms, never inside the draft form. --}}
@php
    use App\Teaching\UnitSlides;

    $canShare = (bool) $unit->permission_slides_share;
@endphp
<div class="x-card x-stack" id="slides" style="gap:1rem;max-width:44rem">
    <h2 class="x-card-h" style="margin:0">Slides of the speaker</h2>
    <x-field-error name="slides" id="slides" target="slides" />

    <p style="margin:0">
        @if ($slides === null)
            No slides yet.
        @else
            {{ UnitSlides::LABELS[$slides['ext']] ?? 'File' }}
            <small class="x-muted">{{ $slides['new'] ? 'New file in the draft' : 'As published' }}</small>
        @endif
    </p>
    @if (! $canShare)
        <p class="x-small" style="margin:0">The speaker has not allowed the slides to be shared. Record the permission first.</p>
    @endif

    @if ($slides !== null)
        <div class="x-row">
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.units.slides.download', $unit) }}">Download to check</a>
        </div>
    @endif

    @if ($canShare)
        <form class="x-stack" style="gap:.75rem" method="POST" enctype="multipart/form-data" novalidate action="{{ route('admin.teaching.units.slides.store', $unit) }}">
            @csrf
            <input type="hidden" name="draft_saved_at" value="{{ $stamp }}">
            <label class="x-field" for="f-slides">
                <span>{{ $slides === null ? 'Slides file' : 'New slides file' }}</span>
                <input class="x-input" id="f-slides" name="slides" type="file" accept=".pdf,.pptx,.odp" aria-describedby="f-slides-help">
                <small id="f-slides-help">PDF, PowerPoint (.pptx) or OpenDocument (.odp), at most 25 MB.</small>
            </label>
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">{{ $slides === null ? 'Add the slides' : 'Replace' }}</button></div>
        </form>
    @endif

    @if ($slides !== null)
        <form method="POST" action="{{ route('admin.teaching.units.slides.destroy', $unit) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="draft_saved_at" value="{{ $stamp }}">
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Remove the slides</button></div>
        </form>
    @endif

    <p class="x-small x-muted" style="margin:0">Files are not checked for viruses. Open them only with up-to-date software.</p>
    <p class="x-small x-muted" style="margin:0">Adding, replacing or removing the slides changes the draft. They are public after you publish.</p>
</div>
