@extends('layouts.site', ['nav' => 'saved', 'title' => 'Saved library', 'description' => 'The publications and searches you want to come back to.'])

@php use App\Database\Citation; @endphp

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Saved library</h1>
                <p>The publications and searches you want to come back to.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if (! $member)
            <div class="x-card x-notice"><x-icon name="save" /><div><strong>Kept in this browser only</strong><p class="x-small" style="margin:.125rem 0 0">Without an account your library stays on this device. <a href="{{ route('login') }}">Sign in</a> and move it into your account.</p></div></div>

            {{-- Shown when scripts are off. The script hides it and shows the list instead. --}}
            <div class="x-card x-row" style="gap:1rem;align-items:flex-start" data-browser-noscript>
                <x-icon name="lock" />
                <div>
                    <h2 class="x-card-h" style="margin:0 0 .25rem">Sign in to save</h2>
                    <p class="x-small" style="margin:0 0 .75rem">Saving without an account works only with scripts switched on in this browser. Members keep their saved library in their account and find it on every device.</p>
                    <a class="btn btn-primary x-btn-sm" href="{{ route('login') }}">Sign in</a>
                </div>
            </div>

            <section id="publications" class="x-stack" style="gap:.875rem" data-browser-list hidden>
                <div class="x-row x-between">
                    <h2 class="x-h2" style="margin:0" tabindex="-1">Publications (<span data-browser-count-heading>0</span>)</h2>
                    <button type="button" class="btn btn-outline x-btn-sm" data-copy="saved-references" data-copied="Your saved publications are copied as references." data-blocked="Copying is blocked here. Open the publications and copy them one by one." hidden>Copy as references</button>
                </div>
                <div class="x-empty" data-browser-empty>Nothing saved yet. Open a publication in the <a href="{{ route('database.index') }}">database</a> and choose “Save”.</div>
                <ul class="x-list" data-browser-items></ul>
                <details class="x-details x-card" style="padding:1rem 1.25rem" data-browser-details hidden>
                    <summary>Show as references</summary>
                    <pre class="x-cite x-pre" id="saved-references" style="margin-top:.75rem"></pre>
                </details>
                <template data-href-base="{{ url('/database') }}" data-aria="Remove :title from my library">
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <a class="x-item-main x-plainlink" href="#">
                                <span class="x-item-meta"></span>
                                <span class="x-item-title"></span>
                                <span class="x-item-by"></span>
                            </a>
                            <button type="button" class="x-link x-rm">Remove</button>
                        </div>
                    </li>
                </template>
            </section>

            <section id="searches" class="x-stack" style="gap:.875rem" data-browser-searches hidden>
                <h2 class="x-h2" style="margin:0" tabindex="-1">Saved searches (<span data-browser-search-count>0</span>)</h2>
                <div class="x-empty" data-browser-search-empty>No saved search yet. Search or filter the <a href="{{ route('database.index') }}">database</a>, then choose “Save this search”.</div>
                <ul class="x-list" data-browser-search-items></ul>
                <template data-run-base="{{ route('database.index') }}" data-feed-base="{{ route('feed.database') }}" data-aria="Remove the search :label from my library">
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Search in the database</span>
                                <span class="x-item-title"></span>
                                <span class="x-item-by">Sign in to get an e-mail when new entries match.</span>
                            </div>
                            <div class="x-row">
                                <a class="btn btn-outline x-btn-sm" href="#" data-run>Run it</a>
                                <a class="x-link" type="application/rss+xml" href="#" data-feed>Follow with a feed</a>
                                <button type="button" class="x-link x-rm">Remove</button>
                            </div>
                        </div>
                    </li>
                </template>
            </section>
        @else
            <div class="x-card x-notice"><x-icon name="check" /><div><strong>Kept in your account</strong><p class="x-small" style="margin:.125rem 0 0">You find the same library on every device where you sign in.</p></div></div>

            @include('saved._move')

            <section id="publications" class="x-stack" style="gap:.875rem">
                @if (session('status'))
                    <p class="x-small" role="status" style="margin:0">{{ session('status') }}</p>
                @endif
                <div class="x-row x-between">
                    <h2 class="x-h2" style="margin:0">Publications ({{ $publications->count() }})</h2>
                    @if ($publications->isNotEmpty())
                        <button type="button" class="btn btn-outline x-btn-sm" data-copy="saved-references" data-copied="Your saved publications are copied as references." data-blocked="Copying is blocked here. Open the publications and copy them one by one." hidden>Copy as references</button>
                    @endif
                </div>
                @if ($publications->isEmpty())
                    <div class="x-empty">Nothing saved yet. Open a publication in the <a href="{{ route('database.index') }}">database</a> and choose “Save”.</div>
                @else
                    <ul class="x-list">
                        @foreach ($publications as $publication)
                            <li class="x-item x-slim">
                                <div class="x-item-row x-admrow">
                                    <a class="x-item-main x-plainlink" href="{{ route('database.show', $publication->slug) }}">
                                        <span class="x-item-meta">{{ $publication->typeLabel() }} · {{ $publication->year }}</span>
                                        <span class="x-item-title">{{ $publication->title }}</span>
                                        <span class="x-item-by">{{ $publication->authors }}</span>
                                        @if ($publication->awaitsReview())
                                            <span class="x-item-tags"><span class="x-tag x-grey">Not reviewed yet</span></span>
                                        @endif
                                    </a>
                                    <form method="POST" action="{{ route('saved.destroy', $publication->slug) }}">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="at" value="saved">
                                        <button type="submit" class="x-link x-rm" aria-label="Remove {{ $publication->title }} from my library">Remove</button>
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <details class="x-details x-card" style="padding:1rem 1.25rem">
                        <summary>Show as references</summary>
                        <pre class="x-cite x-pre" id="saved-references" style="margin-top:.75rem">{{ $publications->map(fn ($p) => Citation::apa($p))->implode("\n") }}</pre>
                    </details>
                @endif
            </section>

            @include('saved._searches')
        @endif
    </div>
@endsection
