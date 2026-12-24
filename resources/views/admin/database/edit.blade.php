@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Edit entry | Database | Admin area'])

@php use App\Database\ReviewList; use App\Models\Publication; @endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'entries'])
    <div class="x-cols">
        <div class="x-stack" style="gap:1rem">
            @if ($publication->status === Publication::MERGED)
                <div class="x-card"><p style="margin:0">This entry was merged into
                    @if ($publication->mergedInto)<a href="{{ route('admin.database.edit', $publication->mergedInto) }}">{{ $publication->mergedInto->title }}</a>@else another entry @endif.
                    It cannot be edited.</p></div>
            @else
                <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.database.update', $publication) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($publication, \App\Http\Controllers\Admin\DatabaseAdminController::FORM_COLUMNS, $publication->atlasStamp()) }}">
                    <div class="x-row x-between">
                        <h2 class="x-card-h" style="margin:0">Edit entry</h2>
                        <a class="x-link" href="{{ route('admin.database.entries') }}">Back to the entries</a>
                    </div>
                    @include('admin.database._fields', ['entry' => $publication])
                    @include('admin.database._people', ['entry' => $publication] + $atlasPeople)
                    <div class="x-row">
                        <button class="btn btn-primary" type="submit">Save</button>
                        @if (ReviewList::waits($publication))
                            <input type="hidden" name="seen_review" value="{{ is_string(old('seen_review')) ? old('seen_review') : ReviewList::stamp($publication) }}">
                            <button class="btn btn-outline" type="submit" name="do" value="belongs">Save, this work belongs</button>
                        @endif
                    </div>
                </form>
            @endif
        </div>
        <aside class="x-stack" style="gap:1rem">
            <div class="x-card">
                <h2 class="x-card-h">Status</h2>
                <p class="x-small">{{ ucfirst($publication->status) }}. @if ($publication->status === Publication::PUBLISHED)<a href="{{ route('database.show', $publication->slug) }}">Open its public page</a>@endif</p>
                @if ($publication->status !== Publication::MERGED)
                    <p class="x-small">Review: {{ [Publication::REVIEWED => 'Reviewed', Publication::OPEN => 'Not reviewed yet', Publication::UNCLEAR => 'Unclear', Publication::OUT => 'Does not belong'][$publication->review] ?? 'Not reviewed yet' }}.</p>
                @endif
                @if ($publication->status === Publication::PUBLISHED)
                    <form method="POST" action="{{ route('admin.database.hide', $publication) }}">
                        @csrf
                        <button class="btn btn-outline x-btn-sm" type="submit">Hide from the database</button>
                    </form>
                @elseif ($publication->status === Publication::HIDDEN)
                    <form method="POST" action="{{ route('admin.database.show', $publication) }}">
                        @csrf
                        <input type="hidden" name="seen_review" value="{{ ReviewList::stamp($publication) }}">
                        <button class="btn btn-outline x-btn-sm" type="submit">Show again</button>
                    </form>
                @endif
                <p class="x-small x-muted" style="margin:.75rem 0 0">Address: /database/{{ $publication->slug }}. Last checked: {{ $publication->checked_at?->format('j F Y') ?? 'never' }}.</p>
            </div>
        </aside>
    </div>
@endsection
