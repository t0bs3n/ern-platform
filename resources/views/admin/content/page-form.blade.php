@php $editing = $page->exists; @endphp
@extends('admin.layout', ['tab' => 'content', 'pageTitle' => ($editing ? 'Edit page' : 'New page').' | Admin area'])

@section('panel')
    <div class="x-cols">
        <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate
              action="{{ $editing ? route('admin.content.pages.update', $page) : route('admin.content.pages.store') }}">
            @csrf
            @if ($editing)
                @method('PUT')
                <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($page, \App\Http\Controllers\Admin\PageController::FORM_COLUMNS) }}">
            @endif
            <div class="x-row x-between">
                <h2 class="x-card-h" style="margin:0">{{ $editing ? 'Edit page' : 'New page' }}</h2>
                <a class="x-link" href="{{ route('admin.tab', 'content') }}">Back to the content</a>
            </div>

            <x-field name="title" label="Title" :value="old('title', $page->title)" mark="required" />
            @if ($editing)
                <p class="x-small x-muted" style="margin:0">Name: {{ $page->slug }}. The site uses it to find this text, so it stays fixed.</p>
            @else
                <x-field name="slug" label="Name" :value="old('slug')" help="Small letters, digits and hyphens, for example code-of-conduct. It cannot be changed later. A new text appears on the site only where a page is built to show it." mark="required" />
            @endif
            <x-textarea name="body" label="Text" :value="old('body', $page->body)" rows="20" help="Markdown: ## for a heading, **bold**, *italic*, - for a list, [text](address) for a link. HTML is shown as plain text." mark="required" />

            <div class="x-row">
                <button class="btn btn-primary" type="submit">Save</button>
                <button class="btn btn-outline" type="submit" name="preview" value="1">Preview</button>
            </div>
        </form>

        @isset($preview)
            <section class="x-card" aria-labelledby="preview-h">
                <h2 class="x-card-h" id="preview-h">Preview <small class="x-muted">not saved</small></h2>
                <article>
                    <h3>{{ $preview->title }}</h3>
                    <div class="entry-content">{{ $preview->bodyHtml() }}</div>
                </article>
            </section>
        @endisset
    </div>
@endsection
