@php $editing = $source->exists; @endphp
@extends('admin.layout', ['tab' => 'content', 'pageTitle' => ($editing ? 'Edit the source' : 'Add a source').' | Admin area'])

@section('panel')
    <div class="x-stack" style="max-width:40rem">
        <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate
              action="{{ $editing ? route('admin.content.press.sources.update', $source) : route('admin.content.press.sources.store') }}">
            @csrf
            @if ($editing)
                @method('PUT')
                <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($source, \App\Http\Controllers\Admin\PressSourceController::FORM_COLUMNS) }}">
            @endif
            <div class="x-row x-between">
                <h2 class="x-card-h" style="margin:0">{{ $editing ? 'Edit the source' : 'Add a source' }}</h2>
                <a class="x-link" href="{{ route('admin.content.press.sources.index') }}">Back to the press sources</a>
            </div>
            <x-field name="name" label="Name" :value="old('name', $source->name)" />
            <x-field name="feed_url" label="Web address of the feed" type="url" :value="old('feed_url', $source->feed_url)" help="The address of the RSS or Atom feed, starting with https://." />
            <x-field name="site_url" label="Website of the source" type="url" :value="old('site_url', $source->site_url)" help="Headlines may link only to this site and to the feed's own site." />
            <div class="x-row"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>
        @if ($editing)
            <div class="x-card x-row">
                <form method="POST" action="{{ route('admin.content.press.sources.'.($source->isPaused() ? 'resume' : 'pause'), $source) }}">
                    @csrf
                    <button class="btn btn-outline" type="submit">{{ $source->isPaused() ? 'Resume' : 'Pause' }}</button>
                </form>
                <a class="btn btn-outline" href="{{ route('admin.content.press.sources.delete', $source) }}">Remove the source</a>
            </div>
        @endif
    </div>
@endsection
