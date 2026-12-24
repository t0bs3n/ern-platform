@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Edit lecture | Autumn program | Admin area'])

@section('panel')
    @include('admin.teaching._nav', ['part' => 'program'])
    <form class="x-card x-stack" style="gap:1rem;max-width:44rem" method="POST" novalidate action="{{ route('admin.teaching.program.lectures.update', $lecture) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($lecture, \App\Http\Controllers\Admin\SeriesLectureAdminController::FORM_COLUMNS) }}">
        <div class="x-row x-between">
            <div>
                <span class="x-item-meta">Series {{ $series->year }} · {{ $series->isPublished() ? 'published' : 'draft' }}</span>
                <h2 class="x-card-h" style="margin:.125rem 0 0">Lecture {{ $lecture->number }}</h2>
            </div>
            <a class="x-link" href="{{ route('admin.teaching.program', ['year' => $series->year]) }}">Back to the autumn program</a>
        </div>
        @if ($series->isPublished())
            <p class="x-small x-muted" style="margin:0">The number cannot change in a published series: the lecture's address is permanent.</p>
        @endif
        @include('admin.teaching._lecture-fields', ['nextNumber' => $lecture->number])
        <div class="x-row"><button class="btn btn-primary" type="submit">Save the lecture</button></div>
    </form>
@endsection
