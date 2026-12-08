@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Autumn program | Teaching | Admin area'])

@section('panel')
    @include('admin.teaching._nav', ['part' => 'program'])
    <div class="x-stack" style="gap:1.5rem">
        @if ($series === null)
            @if ($all->isEmpty())
                <div class="x-empty">No series yet.</div>
            @endif
            @include('admin.teaching._series-form', ['series' => null])
        @else
            <div class="x-row x-between" style="max-width:44rem">
                <form class="x-row" method="GET" action="{{ route('admin.teaching.program') }}">
                    <label class="x-field" for="f-year-pick">
                        <span>Series</span>
                        <select class="x-input" id="f-year-pick" name="year">
                            @foreach ($all as $option)
                                <option value="{{ $option->year }}" @selected($option->id === $series->id)>{{ $option->year }}{{ $option->status === 'published' ? '' : ' (draft)' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="btn btn-outline x-btn-sm" type="submit">Show</button>
                </form>
                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.program', ['new' => 1]) }}">New series</a>
            </div>

            <div class="x-card x-stack" style="gap:.75rem;max-width:44rem">
                <p style="margin:0"><strong>{{ $series->isPublished() ? 'Published on '.$series->published_at->format('j F Y') : 'Draft' }}</strong></p>
                @if ($series->isPublished())
                    <p class="x-small" style="margin:0">This series is public. Changes to dates and topics show on the site at once.</p>
                    <form method="POST" action="{{ route('admin.teaching.program.draft', $series) }}">
                        @csrf
                        <button class="btn btn-outline x-btn-sm" type="submit">Back to draft</button>
                    </form>
                @else
                    <p class="x-small x-muted" style="margin:0">Nothing is public until you publish the series.</p>
                    <form method="POST" action="{{ route('admin.teaching.program.publish', $series) }}">
                        @csrf
                        <button class="btn btn-primary x-btn-sm" type="submit">Publish the series</button>
                    </form>
                @endif
            </div>

            @include('admin.teaching._series-form', ['series' => $series])

            <div class="x-stack" style="gap:1rem">
                <h2 class="x-h2" style="margin:0">Lectures of {{ $series->year }}</h2>
                @if ($series->lectures->isEmpty())
                    <div class="x-empty">No lectures yet.</div>
                @else
                    <div class="x-table">
                        <table class="x-plaintable" style="min-width:46rem">
                            <thead><tr><th>Lecture</th><th>Date and time</th><th>Topic</th><th>Teaching unit</th><th><span class="x-vh">Actions</span></th></tr></thead>
                            <tbody>
                                @foreach ($series->lectures as $lecture)
                                    <tr>
                                        <td>Lecture {{ $lecture->number }}</td>
                                        <td>{{ $lecture->whenText() }}</td>
                                        <td><strong>{{ $lecture->topic }}</strong></td>
                                        <td>{{ $lecture->teachingUnit?->title ?? 'None yet' }}</td>
                                        <td>
                                            <div class="x-row">
                                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.teaching.program.lectures.edit', $lecture) }}">Edit<span class="x-vh"> lecture {{ $lecture->number }}</span></a>
                                                <form method="POST" action="{{ route('admin.teaching.program.lectures.destroy', $lecture) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button class="btn btn-outline x-btn-sm" type="submit">Remove<span class="x-vh"> lecture {{ $lecture->number }}</span></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <form class="x-card x-stack" style="gap:1rem;max-width:44rem" method="POST" novalidate action="{{ route('admin.teaching.program.lectures.store', $series) }}">
                @csrf
                <h2 class="x-card-h" style="margin:0">Add a lecture</h2>
                @include('admin.teaching._lecture-fields', ['lecture' => null])
                <div class="x-row"><button class="btn btn-primary" type="submit">Add the lecture</button></div>
            </form>
        @endif
    </div>
@endsection
