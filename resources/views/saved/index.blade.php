@extends('layouts.site', ['nav' => 'saved', 'title' => 'Saved library', 'description' => 'The publications you want to come back to.'])

@php use App\Database\Citation; @endphp

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Saved library</h1>
                <p>The publications you want to come back to.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if (! $member)
            <div class="x-card x-row" style="gap:1rem;align-items:flex-start">
                <x-icon name="lock" />
                <div>
                    <h2 class="x-card-h" style="margin:0 0 .25rem">Sign in to save</h2>
                    <p class="x-small" style="margin:0 0 .75rem">Members keep their saved library in their account and find it on every device.</p>
                    <a class="btn btn-primary x-btn-sm" href="{{ route('login') }}">Sign in</a>
                </div>
            </div>
        @else
            <div class="x-card x-notice"><x-icon name="check" /><div><strong>Kept in your account</strong><p class="x-small" style="margin:.125rem 0 0">You find the same library on every device where you sign in.</p></div></div>

            <section id="publications" class="x-stack" style="gap:.875rem">
                @if (session('saved_slug') && session('status'))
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
        @endif
    </div>
@endsection
