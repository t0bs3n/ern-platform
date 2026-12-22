@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => ($abstract->exists ? 'Edit abstract' : 'Add an abstract').' | '.$conference->name.' | Admin area'])

@php
    use App\Conference\AbstractLists;
    use App\Models\ConferenceAbstract;
    $isNew = ! $abstract->exists;
    $stored = collect($abstract->sections ?? [])->values()->all();
    $rows = old('sections', $stored);
    $rows = is_array($rows) ? array_map(fn ($row) => is_array($row) ? $row : [], $rows) : [];
    $authorsText = implode(PHP_EOL, $abstract->authors ?? []);
    $referencesText = implode(PHP_EOL, $abstract->references ?? []);
    $keywordsText = implode(', ', $abstract->keywords ?? []);
    $tags = [ConferenceAbstract::DRAFT => ['Draft', 'x-grey'], ConferenceAbstract::PUBLISHED => ['Published', ''], ConferenceAbstract::HIDDEN => ['Hidden', 'x-grey']];
@endphp

@section('panel')
    @include('admin.conference._nav', ['part' => 'abstracts'])
    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" novalidate
        action="{{ $isNew ? route('admin.conference.abstracts.store', $conference) : route('admin.conference.abstracts.update', [$conference, $abstract]) }}">
        @csrf
        @unless ($isNew)
            @method('PUT')
            <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($abstract, \App\Http\Controllers\Admin\ConferenceAbstractController::FORM_COLUMNS) }}">
        @endunless
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">{{ $isNew ? 'Add an abstract to '.$conference->name : 'Edit abstract' }}@unless ($isNew) <span class="x-tag {{ $tags[$abstract->status][1] ?? 'x-grey' }}">{{ $tags[$abstract->status][0] ?? $abstract->status }}</span>@endunless</h2>
            <a class="x-link" href="{{ route('admin.conference.abstracts.index', $conference) }}">Back to the abstracts</a>
        </div>

        <x-field name="title" label="Title" :value="old('title', $abstract->title)" mark="required" />
        <x-field name="byline" label="Authors as printed" :value="old('byline', $abstract->byline)" help="The byline with institutions, as in the book." mark="required" />
        <x-textarea name="author_names" label="Author names" rows="4" :value="old('author_names', $authorsText)" help="One per line." />
        <div class="x-two">
            <x-select name="format" label="Format" :options="ConferenceAbstract::FORMATS" :value="old('format', $abstract->format)" mark="required" />
            <x-field name="book_page" label="Page in the book" type="number" min="1" max="2000" :value="old('book_page', $abstract->book_page)" />
        </div>
        <x-field name="position" label="Position" type="number" min="0" max="100000" :value="old('position', $abstract->position)" help="The order in the book." mark="required" />

        <fieldset class="x-fieldset" id="f-sections" @error('sections') aria-describedby="f-sections-err" @enderror>
            <legend>Sections <small>A section without a heading is added to the one before it as a new paragraph.</small></legend>
            @for ($i = 0; $i < AbstractLists::MAX_SECTIONS; $i++)
                <x-field :name="'sections.'.$i.'.heading'" :id="'f-sec-'.$i.'-heading'" label="Section {{ $i + 1 }}: heading" :value="$rows[$i]['heading'] ?? ''" />
                <x-textarea :name="'sections.'.$i.'.text'" :id="'f-sec-'.$i.'-text'" label="Section {{ $i + 1 }}: text" rows="4" :value="$rows[$i]['text'] ?? ''" :mark="$i === 0 ? 'required' : null" />
            @endfor
            <x-field-error name="sections" id="f-sections" />
        </fieldset>

        <x-field name="keywords" label="Keywords" :value="old('keywords', $keywordsText)" help="Separated by commas." />
        <x-textarea name="references" label="References" rows="8" :value="old('references', $referencesText)" help="One per line." />

        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit">{{ $isNew ? 'Add as a draft' : 'Save' }}</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.abstracts.index', $conference) }}">Cancel</a>
        </div>
    </form>

    @unless ($isNew)
        @include('admin.conference.abstracts._recording')
        <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
            <h2 class="x-card-h" style="margin:0">Visibility</h2>
            @if ($abstract->status !== ConferenceAbstract::PUBLISHED)
                <form class="x-stack" style="gap:.5rem" method="POST" action="{{ route('admin.conference.abstracts.publish', [$conference, $abstract]) }}">
                    @csrf
                    <p class="x-small x-muted" style="margin:0">{{ $abstract->status === ConferenceAbstract::HIDDEN ? 'The abstract is hidden. Publishing shows it on the conference pages again.' : 'The abstract is a draft. Publishing shows it on the conference pages.' }}</p>
                    <div class="x-row"><button class="btn btn-primary x-btn-sm" type="submit">Publish</button></div>
                </form>
            @endif
            @if ($abstract->status !== ConferenceAbstract::HIDDEN)
                <form class="x-stack" style="gap:.5rem" method="POST" action="{{ route('admin.conference.abstracts.hide', [$conference, $abstract]) }}">
                    @csrf
                    <p class="x-small x-muted" style="margin:0">The abstract disappears from the conference pages at once. Nothing is deleted.</p>
                    <div class="x-row"><button class="btn btn-outline x-btn-sm" type="submit">Hide</button></div>
                </form>
            @endif
            @can('administer')
                <a class="x-link" href="{{ route('admin.conference.abstracts.delete', [$conference, $abstract]) }}">Delete this abstract</a>
            @endcan
        </div>
    @endunless
@endsection
