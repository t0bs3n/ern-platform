{{-- "Is this your abstract?" (R4-35): the card of a signed-in member on an abstract page. $claim is the member's own claim or null. --}}
@php
    $listed = auth()->user()?->listed_in_directory && auth()->user()?->approved_at !== null;
@endphp
<div class="x-card" id="author-claim">
    <h2 class="x-card-h">Is this your abstract?</h2>
    <x-field-error name="claim" id="claim-general" target="author-claim" />
    @if ($claim === null)
        <p class="x-small">If you are one of the authors, tell the conference team which one. Once they confirm it, your name on this page links to your researcher page and the abstract is listed there. Only signed-in members see the link, and only if you are listed in the member directory.</p>
        <form method="POST" action="{{ route('members.profile.abstract-claims.store') }}" class="x-stack" style="gap:1rem" novalidate>
            @csrf
            <input type="hidden" name="abstract" value="{{ $abstract->id }}">
            <fieldset class="x-fieldset" id="claim-author" @error('author') aria-describedby="claim-author-err" @enderror>
                <legend>I am</legend>
                @foreach ($offered as $position => $name)
                    <label class="x-check" for="claim-author-{{ $position }}"><input type="radio" id="claim-author-{{ $position }}" name="author" value="{{ $position }}" @checked((string) old('author') === (string) $position) @error('author') aria-invalid="true" @enderror><span>{{ $name }}</span></label>
                @endforeach
                <x-field-error name="author" id="claim-author" />
            </fieldset>
            <x-textarea name="note" id="claim-note" label="A note to the conference team (optional)" :value="old('note')" rows="3" maxlength="500" help="Anything that helps the team check it. At most 500 characters." />
            <div><button class="btn btn-primary x-btn-sm" type="submit">This is my abstract</button></div>
        </form>
    @else
        @if ($claim->isOpen())
            <p class="x-small">You claimed this abstract as {{ $claim->author_name }}. The conference team has not checked it yet.</p>
        @elseif ($claim->isConfirmed())
            <p class="x-small">Your name {{ $claim->author_name }} links to your researcher page.@unless ($listed) You are not listed in the member directory, so nobody sees the link.@endunless</p>
        @else
            <p class="x-small">The conference team did not confirm your claim: {{ $claim->refusal_reason }}</p>
        @endif
        <form method="POST" action="{{ route('members.profile.abstract-claims.destroy', $claim->id) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="back" value="abstract">
            <button class="btn btn-outline x-btn-sm" type="submit">{{ $claim->isOpen() ? 'Withdraw my claim' : ($claim->isConfirmed() ? 'Remove the link' : 'Remove my claim') }}</button>
        </form>
    @endif
</div>
