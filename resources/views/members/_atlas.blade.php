{{-- R9-25: the member's link to their person in the atlas. --}}
<div class="x-card" id="my-atlas">
    <h2 class="x-card-h">Your page in the atlas</h2>
    @if ($atlasPerson)
        @if ($atlasPublic)
            <p class="x-small">You are linked to <a class="x-u" href="{{ route('atlas.person', $atlasPerson->slug) }}">{{ $atlasPerson->name }}</a>. Signed-in members can open your researcher page from there.</p>
        @else
            {{-- The same words for every reason, so that they never say which one it is. --}}
            <p class="x-small">You are linked to {{ $atlasPerson->name }}. This page is not shown in the atlas at the moment. A person has a page from four public works on.</p>
        @endif
        <form method="POST" action="{{ route('members.profile.atlas.destroy') }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-outline" type="submit">Remove the link</button>
        </form>
        @if ($atlasPublic)
            <p class="x-small" style="margin:.75rem 0 0"><a class="x-u" href="{{ route('atlas.report', ['person' => $atlasPerson->slug, 'about' => 'objection']) }}">I do not want to be listed</a> in the atlas.</p>
        @endif
    @else
        <p class="x-small" style="margin:0">Are you in the atlas? Open your page there and click "This is me". You find it under <a class="x-u" href="{{ route('atlas.people') }}">Who studies it?</a></p>
    @endif
</div>
