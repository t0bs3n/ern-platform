@extends('layouts.site', ['formerr' => (($revision ?? false) || in_array(request()->input('do'), ['preview', 'submit'], true)) ? 'sent' : 'saved', 'nav' => 'conferences', 'title' => 'My submission', 'description' => 'My submission to '.$conference->name.'.'])

{{-- "My submission" (R5-04, R5-05, R5-12): the page behind a private link. $state: form, preview, closed, submitted or done; for a revision
     (R5-12): revise, revise-preview, revise-closed and revise-done. Everything typed is
     view data of this one answer. The forms have no `action`, so the address with the token is not in the page. --}}
@section('content')
    <section class="hero-section x-short x-hero-conf">
        <div class="container-ern">
            <div style="max-width:64rem">
                @if ($state !== 'deleted')
                    <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('conferences.index') }}">Conferences</a></li><li><a href="{{ route('conferences.show', $conference) }}">{{ $conference->name }}</a></li><li aria-current="page">My submission</li></ol></nav>
                @endif
                <h1>My submission</h1>
                <p>{{ $conference->name }}, {{ $conference->datesText() }}</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if ($state === 'deleted')
            {{-- R5-39: the plain page after "Delete this draft". No link back: the link does not work anymore. --}}
            <div class="x-card x-notice" role="status" style="max-width:48rem"><x-icon name="check" /><div><strong>The draft is deleted.</strong></div></div>
        @elseif ($state === 'done' || $state === 'revise-done')
            <div class="x-stack" style="max-width:48rem">
                @if ($notice)
                    <div class="x-card x-notice" role="status"><x-icon name="clock" /><div><strong>{{ $notice }}</strong></div></div>
                @endif
                @include('conferences.submit._done', ['revision' => $state === 'revise-done'])
            </div>
        @elseif ($state === 'submitted')
            <div class="x-cols">
                <div class="x-stack">
                    @if ($notice)
                        <div class="x-card x-notice" role="status"><x-icon name="clock" /><div><strong>{{ $notice }}</strong></div></div>
                    @endif
                    @include('submissions._status')
                </div>
                @include('submissions._aside')
            </div>
        @else
            <div class="x-cols">
                <div class="x-stack">
                    @if ($notice)
                        <div class="x-card x-notice" role="status"><x-icon name="check" /><div><strong>{{ $notice }}</strong></div></div>
                    @endif
                    @if ($state === 'delete')
                        {{-- R5-39: the confirmation step. The typed text travels back as hidden fields, so "Cancel" keeps it. --}}
                        <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate>
                            @csrf
                            @include('submissions._typed-hidden')
                            <h2 class="x-card-h" style="margin:0">Delete this draft?</h2>
                            <p style="margin:0">Its text is removed. This cannot be undone.</p>
                            <div class="x-row">
                                <button class="btn btn-primary" type="submit" name="do" value="delete-now">Delete this draft</button>
                                <button class="btn btn-outline" type="submit" name="do" value="edit">Cancel</button>
                            </div>
                        </form>
                    @elseif ($state === 'closed')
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
                        <form method="POST" novalidate>
                            @csrf
                            @include('submissions._typed-hidden')
                            <button class="x-link" type="submit" name="do" value="delete">Delete this draft</button>
                        </form>
                    @elseif ($state === 'revise-closed' || $state === 'revise-received')
                        @if ($state === 'revise-closed')
                        <div class="x-card x-notice" role="status">
                            <x-icon name="clock" />
                            <div>
                                <strong>The date for the revision has passed.</strong>
                                <p class="x-small" style="margin:.125rem 0 0">Please write to {{ config('ern.conference_email') }} and name your reference number.</p>
                            </div>
                        </div>
                        @endif
                        @if ($abstract !== null)
                            <div class="x-card">
                                @if ($posted)
                                    <p class="x-small x-muted" style="margin-bottom:.75rem">Your text is still here, so that you can copy it. Nothing was stored.</p>
                                @endif
                                @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
                            </div>
                        @endif
                    @elseif ($state === 'revise-preview')
                        @include('conferences.submit._preview', ['action' => null, 'onLink' => true])
                    @elseif ($state === 'revise')
                        <div class="x-card x-notice" role="status">
                            <x-icon name="pen" />
                            <div>
                                <strong>You are revising {{ $submission->reference }}</strong>
                                <p class="x-small" style="margin:.125rem 0 0">Change the text where the editor asked for it, then submit the revision.</p>
                            </div>
                        </div>
                        @include('conferences.submit._form', ['action' => null, 'onLink' => true])
                    @elseif ($state === 'preview')
                        @include('conferences.submit._preview', ['action' => null, 'onLink' => true])
                    @else
                        @include('conferences.submit._form', ['action' => null, 'onLink' => true])
                    @endif
                </div>
                @if ($revision)
                    @include('submissions._aside', ['withLinkForm' => false])
                @else
                    @include('conferences.submit._aside', ['onLink' => true])
                @endif
            </div>
        @endif
    </div>
@endsection
