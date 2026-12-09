{{-- One proposal on "My lectures" (R3-15). On the private link the forms have no address of their own: they post to the
     page's own address, so the token appears in no link and no form. Only fields a speaker may see are read here. --}}
@php
    use App\Teaching\ProposalSpeaker;
    use App\Teaching\ProposalStatus;
    use App\Teaching\SpeakerMaterials;
    use App\Teaching\SpeakerPermissions;

    $outcome = ProposalStatus::outcome($proposal);
    $zone = $proposal->series?->timezone ?: 'Europe/Oslo';
    $dateLine = ProposalStatus::dateLine($proposal);
    $own = $viewer === 'link';
    $card = 'revise'.$proposal->id;
    $icon = $outcome !== null ? ($outcome === 'needs_changes' ? 'pen' : 'x') : ((int) $proposal->step >= 7 ? 'check' : 'clock');
    $reviseValues = (int) session('revise_card') === (int) $proposal->id
        ? collect(ProposalSpeaker::REVISE_FIELDS)->mapWithKeys(fn ($field) => [$field => old($field)])->all()
        : collect(ProposalSpeaker::REVISE_FIELDS)->mapWithKeys(fn ($field) => [$field => $proposal->{$field}])->all();
@endphp
<section class="x-card" id="proposal-{{ $proposal->id }}">
    <span class="x-item-meta">Proposal · {{ $proposal->level }}</span>
    <h2 style="font-size:1.375rem;margin:.25rem 0 1rem">{{ $proposal->title }}</h2>
    <div class="x-notice" style="padding:0" role="status">
        <x-icon :name="$icon" />
        <div>
            <strong>{{ ProposalStatus::label($proposal) }}</strong>
            <p class="x-small" style="margin:.125rem 0 0">{{ ProposalStatus::sentence($proposal) }}@if ($dateLine) {{ $dateLine }}@endif</p>
        </div>
    </div>

    @if (ProposalStatus::canWithdraw($proposal))
        <form method="POST" @unless ($own) action="{{ route('teaching.my-lectures.withdraw', $proposal->id) }}" @endunless class="x-row" style="margin-top:1rem">
            @csrf
            @if ($own)<input type="hidden" name="do" value="withdraw">@endif
            <button type="submit" class="x-link">Withdraw this proposal</button>
        </form>
    @endif

    @if (ProposalStatus::canRevise($proposal))
        <form method="POST" @unless ($own) action="{{ route('teaching.my-lectures.revise', $proposal->id) }}" @endunless class="x-form" style="margin-top:1.25rem" novalidate>
            @csrf
            @if ($own)<input type="hidden" name="do" value="revise">@endif
            <p style="margin:0"><strong>Name:</strong> {{ $proposal->name }}<br><strong>E-mail address:</strong> {{ $proposal->email }}</p>
            <p class="x-small x-muted" style="margin:0">To change them, write to the lecture team at {{ $team }}.</p>
            @include('teaching.partials.proposal-fields', ['part' => 'lecture', 'prefix' => 'r'.$proposal->id.'-', 'bag' => $card, 'values' => $reviseValues])
            @include('teaching.partials.proposal-fields', ['part' => 'materials', 'prefix' => 'r'.$proposal->id.'-', 'bag' => $card, 'values' => $reviseValues])
            <div><button class="btn btn-primary x-btn-sm" type="submit">Send the revised proposal</button></div>
        </form>
    @endif

    <h3 style="font-size:1.0625rem;margin:1.25rem 0 .375rem">Feedback from the lecture team</h3>
    @forelse ($proposal->feedback as $row)
        <p class="x-cite" style="user-select:text;margin-bottom:.5rem;white-space:pre-line"><span class="x-muted">{{ $row->created_at->copy()->setTimezone($zone)->format('j F Y') }}:</span> {{ $row->body }}</p>
    @empty
        <p class="x-small x-muted" style="margin:0">None yet.</p>
    @endforelse

    @if (SpeakerPermissions::shows($proposal))
        @include('teaching.partials.permissions')
    @endif

    @if (SpeakerMaterials::canChange($proposal))
        @include('teaching.partials.speaker-materials')
    @endif

    @if (ProposalStatus::showsUploadsNote($proposal))
        <p class="x-small x-muted" style="margin:1.25rem 0 0">Uploads open once your lecture is scheduled.</p>
    @endif
</section>
