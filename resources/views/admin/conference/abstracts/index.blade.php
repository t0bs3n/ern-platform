@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Abstracts of '.$conference->name.' | Admin area'])

@php
    use App\Models\ConferenceAbstract;
    $filtered = $status !== null || $search !== null;
    $link = fn (?string $s) => route('admin.conference.abstracts.index', $conference).($s === null ? '' : '?status='.$s);
    $tags = [ConferenceAbstract::DRAFT => ['Draft', 'x-grey'], ConferenceAbstract::PUBLISHED => ['Published', ''], ConferenceAbstract::HIDDEN => ['Hidden', 'x-grey']];
@endphp

@section('panel')
    @include('admin.conference._nav', ['part' => 'abstracts'])
    <div class="x-card x-stack" style="gap:1rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Abstracts of {{ $conference->name }}</h2>
            <span class="x-row">
                @if ($counts[ConferenceAbstract::DRAFT] > 0)
                    <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.abstracts.publish-drafts', $conference) }}">Publish all drafts</a>
                @endif
                <a class="btn btn-primary x-btn-sm" href="{{ route('admin.conference.abstracts.create', $conference) }}">Add an abstract</a>
            </span>
        </div>

        @if ($conference->isDraft())
            <p class="x-small x-muted" style="margin:0">{{ $conference->name }} is a draft. Published abstracts show once the conference is published.</p>
        @endif

        <p style="margin:0">
            <a class="x-link" href="{{ $link(null) }}">{{ $total }} {{ $total === 1 ? 'abstract' : 'abstracts' }}</a>:
            <a class="x-link" href="{{ $link(ConferenceAbstract::PUBLISHED) }}">{{ $counts[ConferenceAbstract::PUBLISHED] }} published</a>,
            <a class="x-link" href="{{ $link(ConferenceAbstract::DRAFT) }}">{{ $counts[ConferenceAbstract::DRAFT] }} {{ $counts[ConferenceAbstract::DRAFT] === 1 ? 'draft' : 'drafts' }}</a>,
            <a class="x-link" href="{{ $link(ConferenceAbstract::HIDDEN) }}">{{ $counts[ConferenceAbstract::HIDDEN] }} hidden</a>
        </p>

        <form class="x-row" method="GET" action="{{ route('admin.conference.abstracts.index', $conference) }}" style="align-items:flex-end">
            <x-field name="q" label="Search by title" :value="$search" maxlength="200" />
            <x-select name="status" label="Status" :options="['draft' => 'Draft', 'published' => 'Published', 'hidden' => 'Hidden']" :value="$status" placeholder="All" />
            <button class="btn btn-outline x-btn-sm" type="submit">Show</button>
        </form>
        @if ($filtered)
            <p class="x-small x-muted" style="margin:0">{{ $abstracts->count() }} of {{ $total }} {{ $total === 1 ? 'abstract' : 'abstracts' }}. <a class="x-link" href="{{ $link(null) }}">Clear the filters</a></p>
        @endif

        @if ($abstracts->isEmpty())
            <div class="x-empty">{{ $filtered ? 'No abstract matches.' : 'No abstracts yet.' }}</div>
        @else
            <div class="x-table">
                <table class="x-plaintable" style="min-width:52rem">
                    <thead><tr><th>Position</th><th>Title and authors</th><th>Format</th><th>Page</th><th>Recording</th><th>Status</th><th><span class="x-vh">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($abstracts as $abstract)
                            <tr>
                                <td>{{ $abstract->position }}</td>
                                <td><strong>{{ $abstract->title }}</strong><br><span class="x-small x-muted">{{ $abstract->byline }}</span></td>
                                <td>{{ $abstract->formatLabel() }}</td>
                                <td>{{ $abstract->book_page ?? '–' }}</td>
                                <td>
                                    @if ($abstract->showsRecording())
                                        Shown
                                    @elseif ($abstract->recording_agreed && blank($abstract->recording_id))
                                        Agreed, no link yet
                                    @else
                                        None
                                    @endif
                                </td>
                                <td><span class="x-tag {{ $tags[$abstract->status][1] ?? 'x-grey' }}">{{ $tags[$abstract->status][0] ?? $abstract->status }}</span></td>
                                <td><a class="x-link" href="{{ route('admin.conference.abstracts.edit', [$conference, $abstract]) }}">Edit<span class="x-vh"> {{ $abstract->title }}</span></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
