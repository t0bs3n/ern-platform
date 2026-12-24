{{-- One work of the review list (R9-12), as outside text: everything is escaped, the abstract is plain text. --}}
@php
    use App\Atlas\Topics;
    use App\Database\ReviewList;
    $bag = $errors->getBag('work'.$work->id);
    $current = $work->topicKeys();
    // Old input belongs to the one work that was refused, and is what the browser sent.
    $ticked = $bag->any() ? array_filter((array) old('topics', []), 'is_string') : $current;
    $publisher = $work->publisherUrl();
    $looked = $work->awaitsReview() ? null : $work->reviewed_at;
@endphp
<li class="x-item">
    <form class="x-stack" style="gap:.75rem" method="POST" action="{{ $action }}">
        @csrf
        <input type="hidden" name="seen" value="{{ ReviewList::stamp($work) }}">
        <input type="hidden" name="seen_topics" value="{{ ReviewList::topicsStamp($work) }}">
        <div class="x-item-main">
            <span class="x-item-meta">{{ $work->typeLabel() }} · {{ $work->year }}@if ($work->venue !== '') · {{ $work->venue }}@endif</span>
            <span class="x-item-title">{{ $work->title }}</span>
            <span class="x-item-by">{{ $work->authors }}</span>
            @if ($publisher)<span class="x-small"><a href="{{ $publisher }}" rel="noopener noreferrer">Open at the publisher<span class="x-vh">: {{ $work->title }}</span></a></span>@endif
            @if ($looked)<span class="x-small x-muted">Marked unclear on {{ $looked->format('j F Y') }}</span>@endif
            @if ($work->abstract)
                <details class="x-small"><summary>Abstract</summary><p style="white-space:pre-line">{{ $work->abstract }}</p></details>
            @endif
        </div>
        <details class="x-details" @if ($bag->any()) open @endif>
            <summary>Topics: {{ $current === [] ? 'Not sorted yet' : implode(', ', array_map(Topics::short(...), $current)) }}</summary>
            <fieldset class="x-fieldset" id="r{{ $work->id }}" style="margin:.5rem 0 0" @if ($bag->has('topics')) aria-describedby="r{{ $work->id }}-err" @endif>
                <legend>Topics (up to three) <small>Saved with "Belongs".</small></legend>
                <x-field-error name="topics" id="r{{ $work->id }}" bag="work{{ $work->id }}" />
                <div class="x-two x-ticks">
                    @foreach (Topics::keys() as $key)
                        <label class="x-check" for="r{{ $work->id }}-{{ $key }}"><input type="checkbox" id="r{{ $work->id }}-{{ $key }}" name="topics[]" value="{{ $key }}" @checked(in_array($key, $ticked, true))><span>{{ Topics::label($key) }}</span></label>
                    @endforeach
                </div>
            </fieldset>
        </details>
        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit" name="decision" value="belongs">Belongs<span class="x-vh">: {{ $work->title }}</span></button>
            <button class="btn btn-outline x-btn-sm" type="submit" name="decision" value="out">Does not belong<span class="x-vh">: {{ $work->title }}</span></button>
            @if (! $looked)<button class="btn btn-outline x-btn-sm" type="submit" name="decision" value="unclear">Unclear<span class="x-vh">: {{ $work->title }}</span></button>@endif
            <a class="x-link" href="{{ route('admin.database.edit', $work) }}">Check and edit<span class="x-vh">: {{ $work->title }}</span></a>
        </div>
    </form>
</li>
