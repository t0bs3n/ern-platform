@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Reading lists | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'lists'])
    <div>
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">Reading lists</h2>
            <a class="btn btn-primary x-btn-sm" href="{{ route('admin.database.lists.create') }}">New list</a>
        </div>
        <p class="x-small x-muted">Create a list and choose its publications. A list is public once it is published, in the order of its position.</p>
        @if ($lists->isEmpty())
            <div class="x-empty">There are no reading lists yet.</div>
        @else
            <ul class="x-list">
                @foreach ($lists as $list)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Position {{ $list->position }} · {{ $list->publications_count }} {{ (int) $list->publications_count === 1 ? 'publication' : 'publications' }}</span>
                                <span class="x-item-title" style="font-size:.9375rem">{{ $list->name }}</span>
                            </div>
                            <div class="x-row">
                                <span class="x-tag {{ $list->isPublished() ? '' : 'x-grey' }}">{{ $list->isPublished() ? 'Published' : 'Draft' }}</span>
                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.lists.edit', $list) }}">Edit<span class="x-vh"> {{ $list->name }}</span></a>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection
