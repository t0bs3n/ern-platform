@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Teaching library | Teaching | Admin area'])

@php
    use App\Models\TeachingUnit;
    use App\Teaching\WithheldTalks;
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

        @if ($units->isEmpty())
            <div class="x-empty">No teaching units yet.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable" style="min-width:50rem">
                    <thead><tr><th>Teaching unit</th><th>Recording</th><th>Guide and handout</th><th>Permissions</th><th>Version</th><th>Status</th><th><span class="x-vh">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($units as $unit)
                            @php
                                $withheld = WithheldTalks::isWithheld($unit->title);
                                $published = $unit->version_minor !== null;
                            @endphp
                            <tr>
                                <td><strong>{{ $unit->title }}</strong></td>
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
                                <td><a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.units.edit', $unit) }}">Edit<span class="x-vh"> {{ $unit->title }}</span></a></td>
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
    </div>
@endsection
