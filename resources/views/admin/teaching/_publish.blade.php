{{-- Publishing, taking offline and the versions (R3-03). Publishing uses the saved draft only. --}}
@php
    use App\Models\TeachingUnit;
    use App\Teaching\UnitDraft;

    $hasDraft = is_array($unit->draft);
    $isLive = in_array($unit->status, TeachingUnit::PUBLIC_STATUSES, true);
    $chosen = old('status', $isLive ? $unit->status : TeachingUnit::DRAFT);
    $chosen = is_string($chosen) ? $chosen : TeachingUnit::DRAFT;
    $published = $unit->published_at?->copy()->setTimezone(UnitDraft::TIMEZONE);
@endphp
<div class="x-card x-stack" id="unit-publish" style="gap:1rem;max-width:44rem">
    <h2 class="x-card-h" style="margin:0">Publish</h2>
    <form class="x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.teaching.units.publish', $unit) }}">
        @csrf
        <input type="hidden" name="draft_saved_at" value="{{ $stamp }}">
        <x-select name="status" label="What is public after publishing" :options="[TeachingUnit::DRAFT => 'Nothing yet', TeachingUnit::RECORDING => 'The recording, the transcript and the reading list', TeachingUnit::READY => 'The whole teaching unit']" :value="$chosen" />
        @php $shown = []; @endphp
        @foreach (['draft', 'draft_saved_at', 'recording_id', 'recording_provider', 'recording_minutes', 'permission_recording', 'publication_ids'] as $key)
            @if ($errors->first($key) && ! in_array($errors->first($key), $shown, true))
                @php $shown[] = $errors->first($key); @endphp
                <x-field-error :name="$key" :id="'unit-publish-'.$key" target="unit-publish" />
            @endif
        @endforeach
        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit" @disabled(! $hasDraft)>Publish version 1.{{ $next }}</button>
            @unless ($hasDraft)
                <span class="x-small x-muted">Save a draft first.</span>
            @endunless
        </div>
        <p class="x-small x-muted" style="margin:0">Publishing uses the saved draft. Save your changes first.</p>
        <p class="x-small x-muted" style="margin:0">Publishing changes the unit page, the class plans and the package. Nobody is notified. Teachers see the new version number.</p>
    </form>

    @if ($isLive)
        <form class="x-stack" style="gap:.5rem" method="POST" action="{{ route('admin.teaching.units.offline', $unit) }}">
            @csrf
            <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Take offline</button></div>
            <p class="x-small x-muted" style="margin:0">The unit disappears from the library at once. Nothing is deleted.</p>
        </form>
    @endif

    @if ($versions !== null)
        <div>
            <p class="x-small" style="font-weight:600;margin:0 0 .25rem">Versions</p>
            <ul class="x-small x-botlist" style="margin:0">
                <li>1.{{ $unit->version_minor }} published{{ $published ? ' on '.$published->format('j F Y') : '' }}</li>
                @foreach ($versions['older'] as $line)
                    <li>{{ $line->detail }} published on {{ $line->created_at->copy()->setTimezone(UnitDraft::TIMEZONE)->format('j F Y') }}</li>
                @endforeach
                @if ($unit->version_minor > 0 && $versions['notAllListed'])
                    <li>Older versions are not listed.</li>
                @endif
            </ul>
        </div>
    @endif
</div>
