{{-- "From the abstract" (R4-21): outside the draft, a change takes effect at once. Their own forms, never inside the draft form. --}}
<div class="x-card x-stack" id="abstract" style="gap:1rem;max-width:44rem">
    <h2 class="x-card-h" style="margin:0">From the abstract</h2>
    <p class="x-small x-muted" style="margin:0">For a unit made from a conference talk. The link takes effect at once and is not part of the draft. Visitors see it only when the unit and the abstract are both public.</p>
    <x-field-error name="abstract" id="abstract" target="abstract" />

    @if ($abstractLinked === null)
        <p style="margin:0">No abstract is linked.</p>
    @else
        <div class="x-item-row x-admrow">
            <div class="x-item-main">
                <span class="x-item-meta">{{ $abstractLinked->conference?->name }}@unless ($abstractLinkedPublic) <span class="x-tag x-grey">Not public: the link is not shown</span>@endunless</span>
                <span class="x-item-title" style="font-size:.9375rem">{{ $abstractLinked->title }}</span>
            </div>
            <form method="POST" action="{{ route('admin.teaching.units.abstract.unlink', $unit) }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="aq" value="{{ $abstractQuery }}">
                <button class="btn btn-outline x-btn-sm" type="submit">Remove the link<span class="x-vh"> to {{ $abstractLinked->title }}</span></button>
            </form>
        </div>
    @endif

    <form method="GET" action="{{ route('admin.teaching.units.edit', $unit) }}#abstract" class="x-filters" role="search">
        <label class="x-select" for="abstract-q"><span>Find an abstract</span>
            <input id="abstract-q" name="aq" type="search" value="{{ $abstractQuery }}" maxlength="200" placeholder="Title or authors" autocomplete="off">
        </label>
        <button class="btn btn-outline x-btn-sm" type="submit">Find</button>
    </form>
    @if ($abstractQuery !== '')
        @if ($abstractFound->isEmpty())
            <p class="x-small x-muted" style="margin:0">No published abstract found, or the matches are linked to a unit already.</p>
        @else
            <ul class="x-list" style="margin:0">
                @foreach ($abstractFound as $candidate)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">{{ $candidate->conference?->name }} · {{ $candidate->byline }}</span>
                                <span class="x-item-title" style="font-size:.9375rem">{{ $candidate->title }}</span>
                            </div>
                            <form method="POST" action="{{ route('admin.teaching.units.abstract.link', $unit) }}">
                                @csrf
                                <input type="hidden" name="abstract_id" value="{{ $candidate->id }}">
                                <input type="hidden" name="aq" value="{{ $abstractQuery }}">
                                <button class="btn btn-primary x-btn-sm" type="submit">Link<span class="x-vh"> {{ $candidate->title }}</span></button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
