@extends('layouts.site', ['formerr' => 'saved', 'nav' => 'conferences', 'title' => 'My submission', 'description' => 'My submission to '.$conference->name.'.'])

{{-- "My submission" (R5-04, R5-05): the page behind a private link. $state: form, preview, closed, submitted or done. Everything typed is
     view data of this one answer. The forms have no `action`, so the address with the token is not in the page. --}}
@section('content')
    <section class="hero-section x-short x-hero-conf">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('conferences.index') }}">Conferences</a></li><li><a href="{{ route('conferences.show', $conference) }}">{{ $conference->name }}</a></li><li aria-current="page">My submission</li></ol></nav>
                <h1>My submission</h1>
                <p>{{ $conference->name }}, {{ $conference->datesText() }}</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if ($state === 'done' || $state === 'submitted')
            <div class="x-stack" style="max-width:48rem">
                @if ($notice)
                    <div class="x-card x-notice" role="status"><x-icon name="clock" /><div><strong>{{ $notice }}</strong></div></div>
                @endif
                @if ($state === 'done')
                    @include('conferences.submit._done')
                @else
                    <div class="x-card">
                        <span class="x-item-meta">Reference number {{ $submission->reference }} · {{ \App\Conference\SubmissionWindow::FORMATS[(string) $submission->format] ?? '' }} · {{ $submission->strand }}</span>
                        <h2 style="font-size:1.375rem;margin:.25rem 0 1rem">{{ $submission->title }}</h2>
                    </div>
                @endif
            </div>
        @else
            <div class="x-cols">
                <div class="x-stack">
                    @if ($notice)
                        <div class="x-card x-notice" role="status"><x-icon name="check" /><div><strong>{{ $notice }}</strong></div></div>
                    @endif
                    @if ($state === 'closed')
                        <div class="x-card x-notice" role="status">
                            <x-icon name="clock" />
                            <div>
                                <strong>The deadline has passed. This draft was not submitted.</strong>
                                <p class="x-small" style="margin:.125rem 0 0">Drafts that were not submitted are deleted 30 days after the deadline.</p>
                            </div>
                        </div>
                        @if ($abstract !== null)
                            <div class="x-card">
                                @if ($posted)
                                    <p class="x-small x-muted" style="margin-bottom:.75rem">Your text is still here, so that you can copy it. Nothing was stored.</p>
                                @endif
                                @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
                            </div>
                        @endif
                    @elseif ($state === 'preview')
                        @include('conferences.submit._preview', ['action' => null, 'onLink' => true])
                    @else
                        @include('conferences.submit._form', ['action' => null, 'onLink' => true])
                    @endif
                </div>
                @include('conferences.submit._aside')
            </div>
        @endif
    </div>
@endsection
