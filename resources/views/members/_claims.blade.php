{{-- "Abstracts I claimed" on My details (R4-35): the member's own claims only. $claims comes from AuthorClaims::forMember(). --}}
@php $listedMe = $member->listed_in_directory && $member->approved_at !== null; @endphp
<div class="x-card" id="abstract-claims">
    <h2 class="x-card-h">Abstracts I claimed</h2>
    <x-field-error name="claim" id="claims-general" target="abstract-claims" />
    <ul class="x-stack" style="gap:1rem;list-style:none;margin:0;padding:0">
        @foreach ($claims as $claim)
            @php $abstract = $claim->conferenceAbstract; @endphp
            <li class="x-stack" style="gap:.5rem">
                <p style="margin:0">
                    @if ($abstract !== null && $abstract->isPublic())
                        <a class="x-link" href="{{ route('conferences.abstract', [$abstract->conference->slug, $abstract->id]) }}">{{ $abstract->title }}</a>
                    @else
                        An abstract that is no longer public
                    @endif
                    <br><span class="x-small x-muted">{{ $abstract?->conference?->name }} · as {{ $claim->author_name }}</span>
                </p>
                @if ($claim->isOpen())
                    <p class="x-small" style="margin:0">The conference team has not checked it yet.</p>
                @elseif ($claim->isConfirmed())
                    <p class="x-small" style="margin:0">Your name {{ $claim->author_name }} links to your researcher page.@unless ($listedMe) You are not listed in the member directory, so nobody sees the link.@endunless</p>
                @else
                    <p class="x-small" style="margin:0">The conference team did not confirm your claim: {{ $claim->refusal_reason }}</p>
                @endif
                <form method="POST" action="{{ route('members.profile.abstract-claims.destroy', $claim->id) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline x-btn-sm" type="submit">{{ $claim->isOpen() ? 'Withdraw my claim' : ($claim->isConfirmed() ? 'Remove the link' : 'Remove my claim') }}</button>
                </form>
            </li>
        @endforeach
    </ul>
</div>
