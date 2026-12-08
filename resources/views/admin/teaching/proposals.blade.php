@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Proposals | Teaching | Admin area'])

@php
    use App\Models\LectureProposal;
    use App\Teaching\ProposalStatus;
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'proposals'])
    <div class="x-row"><a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.proposals.create') }}">Add a proposal by hand</a></div>
    @if ($proposals->isEmpty())
        <div class="x-empty">No proposals yet.</div>
    @else
        <ul class="x-list">
            @foreach ($proposals as $proposal)
                @php $open = ProposalStatus::outcome($proposal) === null; @endphp
                <li class="x-item">
                    <div class="x-item-row x-admrow">
                        <div class="x-item-main">
                            <span class="x-item-meta">{{ $proposal->name }} · {{ $proposal->level }}</span>
                            <span class="x-item-title">{{ $proposal->title }}</span>
                        </div>
                        <div class="x-row">
                            <span class="x-tag{{ $open && (int) $proposal->step === 7 ? '' : ' x-grey' }}">{{ $open ? 'Step '.((int) $proposal->step + 1).' of 8: '.LectureProposal::STEPS[(int) $proposal->step] : ProposalStatus::label($proposal) }}</span>
                            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.proposals.show', $proposal) }}">Open<span class="x-vh"> {{ $proposal->title }}</span></a>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
