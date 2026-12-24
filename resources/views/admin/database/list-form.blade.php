@php $editing = $list->exists; @endphp
@extends('admin.layout', ['tab' => 'database', 'pageTitle' => ($editing ? 'Edit list' : 'New list').' | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'lists'])
    <div class="x-cols">
        <div class="x-stack" style="gap:1.25rem">
            <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ $editing ? route('admin.database.lists.update', $list) : route('admin.database.lists.store') }}">
                @csrf
                @if ($editing)
                    @method('PUT')
                    <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($list, \App\Http\Controllers\Admin\ReadingListAdminController::FORM_COLUMNS) }}">
                @endif
                <div class="x-row x-between">
                    <h2 class="x-card-h" style="margin:0">{{ $editing ? 'Edit list' : 'New list' }}</h2>
                    <a class="x-link" href="{{ route('admin.database.lists') }}">Back to the lists</a>
                </div>
                <x-field name="name" label="Name" :value="old('name', $list->name)" mark="required" />
                <x-field name="note" label="The line under the name" :value="old('note', $list->note)" help="One sentence on what the list is for." mark="required" />
                <div class="x-two">
                    <x-select name="order" label="Order of the publications" :options="['newest_first' => 'Newest first', 'oldest_first' => 'Oldest first']" :value="old('order', $list->order)" mark="required" />
                    <x-field name="position" label="Position among the lists" type="number" :value="old('position', $list->position)" help="Smaller numbers come first. Leave empty to put a new list last." />
                </div>
                <div class="x-row"><button class="btn btn-primary" type="submit">{{ $editing ? 'Save' : 'Save as a draft' }}</button></div>
            </form>

            @if ($editing)
                @php $entries = $list->publications()->orderBy('year', $list->order === 'oldest_first' ? 'asc' : 'desc')->orderBy('title')->get(); @endphp
                <div class="x-card">
                    <h2 class="x-card-h">Publications in the list ({{ $entries->count() }})</h2>
                    @if ($entries->isEmpty())
                        <p class="x-small x-muted" style="margin:0">None yet. Find publications below and add them.</p>
                    @else
                        <ul class="x-list">
                            @foreach ($entries as $entry)
                                <li class="x-item x-slim">
                                    <div class="x-item-row x-admrow">
                                        <div class="x-item-main">
                                            <span class="x-item-meta">{{ $entry->year }}@if (! $entry->isPublished()) · {{ ucfirst($entry->status) }}, not shown in the list @endif</span>
                                            <span class="x-item-title" style="font-size:.9375rem">{{ $entry->title }}</span>
                                        </div>
                                        <form method="POST" action="{{ route('admin.database.lists.remove', [$list, $entry]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-outline x-btn-sm" type="submit">Remove<span class="x-vh"> {{ $entry->title }}</span></button>
                                        </form>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                <div class="x-card">
                    <h2 class="x-card-h">Add a publication</h2>
                    <form method="GET" action="{{ route('admin.database.lists.edit', $list) }}" class="x-filters" role="search">
                        <label class="x-select" for="add-q"><span>Find</span>
                            <input id="add-q" name="q" type="search" value="{{ $q }}" maxlength="200" placeholder="Title, author or DOI" autocomplete="off">
                        </label>
                        <button class="btn btn-outline x-btn-sm" type="submit">Find</button>
                    </form>
                    @if ($q !== '')
                        @if ($found->isEmpty())
                            <p class="x-small x-muted" style="margin:.75rem 0 0">No published entry found, or all matches are in the list already.</p>
                        @else
                            <ul class="x-list" style="margin-top:.75rem">
                                @foreach ($found as $candidate)
                                    <li class="x-item x-slim">
                                        <div class="x-item-row x-admrow">
                                            <div class="x-item-main">
                                                <span class="x-item-meta">{{ $candidate->year }} · {{ $candidate->authors }}</span>
                                                <span class="x-item-title" style="font-size:.9375rem">{{ $candidate->title }}</span>
                                            </div>
                                            <form method="POST" action="{{ route('admin.database.lists.add', $list) }}">
                                                @csrf
                                                <input type="hidden" name="publication_id" value="{{ $candidate->id }}">
                                                <button class="btn btn-primary x-btn-sm" type="submit">Add<span class="x-vh"> {{ $candidate->title }}</span></button>
                                            </form>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </div>
            @endif
        </div>

        @if ($editing)
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h2 class="x-card-h">Status</h2>
                    @if ($list->isPublished())
                        <p class="x-small">Published. <a href="{{ route('database.list', $list->slug) }}">Open the public list</a></p>
                        <form method="POST" action="{{ route('admin.database.lists.draft', $list) }}">
                            @csrf
                            <button class="btn btn-outline x-btn-sm" type="submit">Back to draft</button>
                        </form>
                    @else
                        <p class="x-small">Draft. Only this tab shows it.</p>
                        <form method="POST" action="{{ route('admin.database.lists.publish', $list) }}">
                            @csrf
                            <button class="btn btn-primary x-btn-sm" type="submit">Publish</button>
                        </form>
                    @endif
                    <p class="x-small" style="margin:1rem 0 0"><a class="x-link" href="{{ route('admin.database.lists.delete', $list) }}">Delete the list</a></p>
                </div>
            </aside>
        @endif
    </div>
@endsection
