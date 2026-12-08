@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Teaching library | Teaching | Admin area'])

@php
    use App\Models\TeachingUnit;
    use App\Teaching\MaterialsAcceptance;
    use App\Teaching\ProposalStatus;
    use App\Teaching\UnitDraft;
    use App\Teaching\WithheldTalks;

    // The tag under a title when the speaker sent changes that the team has not accepted yet (R3-24).
    $sentTag = fn ($proposal): ?string => $proposal !== null && MaterialsAcceptance::waiting($proposal)
        ? 'Changes from the speaker to review, sent '.$proposal->materials_sent_at->setTimezone(UnitDraft::TIMEZONE)->format('j F Y')
        : null;
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'library'])
    <div class="x-stack" style="gap:1.5rem">
        <form class="x-card x-stack" style="gap:1rem;max-width:44rem" method="POST" novalidate action="{{ route('admin.teaching.store') }}">
            @csrf
            <h2 class="x-card-h" style="margin:0">New teaching unit</h2>
            <x-field name="title" label="Title" :value="old('title')" mark="required" help="The address of the unit is made from this title once. It does not change later." />
            <div class="x-row"><button class="btn btn-primary" type="submit">Create the teaching unit</button></div>
        </form>

        @if ($units->isEmpty() && $proposals->isEmpty())
            <div class="x-empty">No teaching units yet.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable" style="min-width:50rem">
                    <thead><tr><th>Teaching unit</th><th>Recording</th><th>Guide and handout</th><th>Permissions</th><th>Version</th><th>Status</th><th><span class="x-vh">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($proposals as $proposal)
                            @php
                                $tag = $sentTag($proposal);
                            @endphp
                            <tr>
                                <td><strong>{{ $proposal->title }}</strong>@if ($tag)<br><span class="x-tag">{{ $tag }}</span>@endif</td>
                                <td>Not yet</td>
                                <td>In preparation</td>
                                <td>{{ $proposal->perm_recording ? 'Signed' : 'Asked' }}</td>
                                <td>Draft</td>
                                <td>{{ ProposalStatus::label($proposal) }}</td>
                                <td>
                                    @unless (WithheldTalks::isWithheld($proposal->title))
                                        <form method="POST" action="{{ route('admin.teaching.proposals.unit', $proposal) }}">
                                            @csrf
                                            <button class="btn btn-outline x-btn-sm" type="submit">Create the teaching unit<span class="x-vh"> from {{ $proposal->title }}</span></button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                        @foreach ($units as $unit)
                            @php
                                $withheld = WithheldTalks::isWithheld($unit->title);
                                $published = $unit->version_minor !== null;
                                $tag = $sentTag($unit->proposal);
                            @endphp
                            <tr>
                                <td><strong>{{ $unit->title }}</strong>@if ($tag)<br><span class="x-tag">{{ $tag }}</span>@endif</td>
                                <td>{{ $unit->recording_id !== null && $unit->recording_minutes !== null ? 'Ready' : 'Not yet' }}</td>
                                <td>{{ $unit->status === TeachingUnit::READY ? 'Ready' : 'In preparation' }}</td>
                                <td>{{ $unit->permission_recording ? 'Signed' : 'Asked' }}</td>
                                <td>{{ $published ? '1.'.$unit->version_minor.($unit->draft_saved_at !== null ? ', draft saved' : '') : 'Draft' }}</td>
                                <td>
                                    @if ($withheld)
                                        {{ WithheldTalks::MESSAGE }}
                                    @elseif ($unit->status === TeachingUnit::DRAFT)
                                        Draft
                                    @elseif (! $unit->isPublic())
                                        Offline
                                    @else
                                        {{ $unit->status === TeachingUnit::READY ? 'Published' : 'Recording only' }}
                                    @endif
                                </td>
                                <td>
                                    <div class="x-row">
                                        <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.units.edit', $unit) }}">Edit<span class="x-vh"> {{ $unit->title }}</span></a>
                                        @if ($tag)
                                            <form method="POST" action="{{ route('admin.teaching.units.accept', $unit) }}">
                                                @csrf
                                                <input type="hidden" name="sent_at" value="{{ $unit->proposal->materials_sent_at->getTimestamp() }}">
                                                <button class="btn btn-outline x-btn-sm" type="submit">Accept the changes<span class="x-vh"> for {{ $unit->title }}</span></button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($units->hasPages())
                <nav class="news-pagination" aria-label="Teaching library pages">
                    @if (! $units->onFirstPage())<a class="page-numbers" href="{{ $units->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $units->currentPage() }}</span>
                    @if ($units->hasMorePages())<a class="page-numbers" href="{{ $units->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
        <p class="x-small x-muted" style="margin:0">Speakers update their own material in “My lectures”. It goes public only after the lecture team has accepted it here.</p>
    </div>
@endsection
