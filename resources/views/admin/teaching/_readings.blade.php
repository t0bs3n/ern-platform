{{-- The essential readings of the draft (R3-03). Each action is its own form and reloads the page: no script. --}}
<div class="x-card x-stack" id="readings" style="gap:1rem;max-width:44rem">
    <h2 class="x-card-h" style="margin:0">Essential readings</h2>
    <p class="x-small x-muted" style="margin:0">Changes to the readings are saved in the draft at once. Save your other changes first.</p>
    <x-field-error name="readings" id="readings" target="readings" />

    @if ($readings === [])
        <p class="x-small x-muted" style="margin:0">No readings yet. Find publications below and add them.</p>
    @else
        <ol class="x-list" style="margin:0;padding:0;list-style:none">
            @foreach ($readings as $position => $reading)
                @php $publication = $reading['publication']; @endphp
                <li class="x-item x-slim">
                    <div class="x-item-row x-admrow">
                        <div class="x-item-main">
                            <span class="x-item-meta">
                                @if ($publication){{ $publication->year }} · {{ $publication->authors }}@else Unknown entry @endif
                                @if (! $publication || $publication->status !== \App\Models\Publication::PUBLISHED) <span class="x-tag x-grey">No longer in the database</span>@endif
                                @if ($publication?->awaitsReview()) <span class="x-tag x-grey">Not reviewed yet</span>@endif
                            </span>
                            <span class="x-item-title" style="font-size:.9375rem">{{ $publication?->title ?? 'This entry does not exist any more' }}</span>
                        </div>
                        <div class="x-row">
                            @foreach (['up' => 'Move up', 'down' => 'Move down'] as $direction => $label)
                                @continue(($direction === 'up' && $loop->parent->first) || ($direction === 'down' && $loop->parent->last))
                                <form method="POST" action="{{ route('admin.teaching.units.readings.move', $unit) }}">
                                    @csrf
                                    <input type="hidden" name="publication_id" value="{{ $reading['id'] }}">
                                    <input type="hidden" name="direction" value="{{ $direction }}">
                                    <input type="hidden" name="draft_saved_at" value="{{ $stamp }}">
                                    <input type="hidden" name="q" value="{{ $q }}">
                                    <button class="btn btn-outline x-btn-sm" type="submit">{{ $label }}<span class="x-vh"> {{ $publication?->title }}</span></button>
                                </form>
                            @endforeach
                            <form method="POST" action="{{ route('admin.teaching.units.readings.remove', [$unit, $reading['id']]) }}">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="draft_saved_at" value="{{ $stamp }}">
                                <input type="hidden" name="q" value="{{ $q }}">
                                <button class="btn btn-outline x-btn-sm" type="submit">Remove<span class="x-vh"> {{ $publication?->title }}</span></button>
                            </form>
                        </div>
                    </div>
                </li>
            @endforeach
        </ol>
    @endif

    <form method="GET" action="{{ route('admin.teaching.units.edit', $unit) }}#readings" class="x-filters" role="search">
        <label class="x-select" for="reading-q"><span>Find</span>
            <input id="reading-q" name="q" type="search" value="{{ $q }}" maxlength="200" placeholder="Title, author or DOI" autocomplete="off">
        </label>
        <button class="btn btn-outline x-btn-sm" type="submit">Find</button>
    </form>
    @if ($q !== '')
        @if ($found->isEmpty())
            <p class="x-small x-muted" style="margin:0">No published entry found, or all matches are in the readings already.</p>
        @else
            <ul class="x-list" style="margin:0">
                @foreach ($found as $candidate)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">{{ $candidate->year }} · {{ $candidate->authors }}@if ($candidate->awaitsReview()) <span class="x-tag x-grey">Not reviewed yet</span>@endif</span>
                                <span class="x-item-title" style="font-size:.9375rem">{{ $candidate->title }}</span>
                            </div>
                            <form method="POST" action="{{ route('admin.teaching.units.readings.add', $unit) }}">
                                @csrf
                                <input type="hidden" name="publication_id" value="{{ $candidate->id }}">
                                <input type="hidden" name="draft_saved_at" value="{{ $stamp }}">
                                <input type="hidden" name="q" value="{{ $q }}">
                                <button class="btn btn-primary x-btn-sm" type="submit">Add<span class="x-vh"> {{ $candidate->title }}</span></button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
