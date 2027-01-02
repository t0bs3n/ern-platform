@extends('layouts.site', ['formerr' => 'sent', 'nav' => 'database', 'title' => $publication->title, 'description' => $publication->summary ?: \Illuminate\Support\Str::limit($publication->authors.' ('.$publication->year.').'.($publication->venue !== '' ? ' '.$publication->venue : ''), 150)])

@php
    use App\Atlas\Topics;
    use App\Database\Citation;
    use App\Http\Controllers\DatabaseController;
    use App\Models\Publication;
    $id = 'pub-'.$publication->id;
    $surnames = Citation::surnames($publication);
    $inLists = $publication->readingLists()->published()->orderBy('position')->get();
@endphp

@push('head')
    <link rel="canonical" href="{{ route('database.show', $publication->slug) }}">
@endpush

@section('content')
    <div class="container-ern content-wrap x-abstract">
        <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('database.index') }}">Database</a></li><li aria-current="page">{{ $publication->typeLabel() }}</li></ol></nav>
        <div class="x-cols">
            <article>
                <p class="x-small x-muted" style="margin-bottom:.5rem">{{ $publication->typeLabel() }} · {{ $publication->year }}{{ $publication->venue !== '' ? ' · '.$publication->venue : '' }}</p>
                <h1>{{ $publication->title }}</h1>
                <p class="x-muted x-lead">{{ $publication->authors }}</p>
                <div class="x-item-tags" style="margin-bottom:1.25rem">
                    @if ($publication->awaitsReview())
                        <span class="x-tag x-grey">Not reviewed yet</span>
                    @endif
                    @foreach ($publication->topicKeys() as $key)
                        <a class="x-tag x-grey" href="{{ route('database.index', ['topic' => $key]) }}">{{ Topics::short($key) }}</a>
                    @endforeach
                    @if ($publication->open_access)
                        <span class="x-tag x-grey">Open access</span>
                    @endif
                    <span class="x-tag x-grey">{{ Publication::LANGUAGES[$publication->language] ?? strtoupper($publication->language) }}</span>
                </div>
                @if ($publication->awaitsReview())
                    <p class="x-small">Found by machine, not yet reviewed by a person. Expect mistakes. <a href="#report">Report a problem with this entry</a></p>
                @endif
                @if ($publication->keywordList() !== [])
                    <p class="x-small"><strong>Keywords:</strong> {{ implode(', ', $publication->keywordList()) }}</p>
                @endif
                @if ($publication->summary)
                    <p>{{ $publication->summary }}</p>
                @endif

                {{-- R2-06: the publication's own abstract is for signed-in members only. Guests get no heading and no hint. --}}
                @can('use-member-area')
                    @if (filled($publication->abstract))
                        <h2 id="abstract" style="font-size:1.0625rem;margin:1.5rem 0 .5rem">Abstract from the publication</h2>
                        @foreach (preg_split('/\R\s*\R/u', trim($publication->abstract), -1, PREG_SPLIT_NO_EMPTY) as $part)
                            <p>{{ trim($part) }}</p>
                        @endforeach
                        @if (in_array($publication->abstract_source, ['crossref', 'openalex'], true))
                            <p class="x-small x-muted">Abstract from the publication, via {{ $publication->abstract_source === 'crossref' ? 'Crossref' : 'OpenAlex' }}</p>
                        @endif
                    @endif
                @endcan

                <h2 style="font-size:1.0625rem;margin:1.5rem 0 .5rem">Cite this publication</h2>
                <p class="x-cite" id="{{ $id }}-cite">{{ Citation::apa($publication) }}</p>
                <div class="x-row" style="margin:.75rem 0">
                    <button type="button" class="btn btn-primary x-btn-sm" data-copy="{{ $id }}-cite" data-copied="Citation copied" data-blocked="Copying is blocked here. Select the citation and copy it." hidden>Copy citation</button>
                    @if ($publication->publisherUrl())
                        <a class="btn btn-outline x-btn-sm" href="{{ $publication->publisherUrl() }}" rel="noopener noreferrer" target="_blank">Open at the publisher<span class="x-vh"> (opens in a new tab)</span></a>
                    @endif
                </div>
                <details class="x-details">
                    <summary>BibTeX</summary>
                    <pre class="x-cite x-pre" id="{{ $id }}-bib">{{ Citation::bibtex($publication) }}</pre>
                    <button type="button" class="btn btn-outline x-btn-sm" data-copy="{{ $id }}-bib" data-copied="BibTeX entry copied. It is also shown above." data-blocked="The BibTeX entry is shown above. Select it and copy it." hidden>Copy BibTeX</button>
                </details>
            </article>

            <aside class="x-stack" style="gap:1rem">
                <div class="x-card" id="keep">
                    <h2 class="x-card-h">Keep and share</h2>
                    <div class="x-stack" style="gap:.625rem;align-items:flex-start">
                        @include('database._save', ['publication' => $publication, 'variant' => 'page'])
                        @include('database._browser_note')
                        <span hidden id="{{ $id }}-link">{{ route('database.show', $publication->slug) }}</span>
                        <button type="button" class="btn btn-outline x-btn-sm" data-copy="{{ $id }}-link" data-copied="The link is copied." data-blocked="Copying is blocked here. Copy the address from the address bar." hidden>Copy the link to this page</button>
                    </div>
                </div>
                @if ($surnames || $inLists->isNotEmpty())
                    <div class="x-card">
                        <h2 class="x-card-h">More like this</h2>
                        @if ($surnames)
                            <p class="x-small" style="margin-bottom:.5rem"><span class="x-muted">By </span>@foreach ($surnames as $name)<a href="{{ route('database.index', ['author' => $name]) }}">{{ $name }}</a>@if (! $loop->last), @endif
@endforeach</p>
                        @endif
                        @if ($inLists->isNotEmpty())
                            <p class="x-small" style="margin:0"><span class="x-muted">In the reading list </span>@foreach ($inLists as $readingList)<a href="{{ route('database.list', $readingList->slug) }}">{{ $readingList->name }}</a>@if (! $loop->last), @endif
@endforeach</p>
                        @endif
                    </div>
                @endif
                <div class="x-card">
                    <h2 class="x-card-h">About this entry</h2>
                    <dl class="x-facts x-small x-facts-narrow" style="margin-bottom:.75rem">
                        <div><dt>Type</dt><dd>{{ $publication->typeLabel() }}, published</dd></div>
                        <div><dt>Details from</dt><dd>{{ DatabaseController::sourceLabel($publication->source) }}</dd></div>
                        <div><dt>Summary</dt><dd>{{ $publication->summary ? 'Written by the ERN database team' : 'None' }}</dd></div>
                        <div><dt>Added</dt><dd>{{ $publication->added_at ? $publication->added_at->format('j F Y') : ($publication->source === 'literature' ? 'With the literature database' : 'With the first import') }}</dd></div>
                        {{-- Never who. Entries from before the review existed are reviewed without a date: no line. --}}
                        @if ($publication->awaitsReview())
                            <div><dt>Reviewed</dt><dd>Not yet</dd></div>
                        @elseif ($publication->reviewed_at)
                            <div><dt>Reviewed</dt><dd>{{ $publication->reviewed_at->format('F Y') }}</dd></div>
                        @endif
                        @if ($publication->citations > 0)
                            <div><dt>Cited</dt><dd>{{ number_format($publication->citations) }} {{ $publication->citations === 1 ? 'time' : 'times' }}{{ $publication->citations_on ? ' (as of '.$publication->citations_on->format('F Y').')' : '' }}</dd></div>
                        @endif
                        {{-- "Last checked" would contradict "Reviewed: Not yet". --}}
                        @if ($publication->checked_at && ! $publication->awaitsReview())
                            <div><dt>Last checked</dt><dd>{{ $publication->checked_at->format('F Y') }}</dd></div>
                        @endif
                    </dl>
                    {{-- R2-14: anyone may send a note. Only the entry and the note are stored. --}}
                    <div id="report">
                        @if (session('reported'))
                            <p class="x-small" role="status" style="margin:0 0 .5rem">Thank you. The Database Lead reads your note.</p>
                        @endif
                        <details class="x-details"{{ $errors->report->any() ? ' open' : '' }}>
                            <summary>Report a problem with this entry</summary>
                            <form method="POST" action="{{ route('database.report', $publication->slug) }}" style="margin-top:.5rem">
                                @csrf
                                <label class="x-field" for="rep-in" style="margin-bottom:.5rem">
                                    <span>What is wrong?</span>
                                    <textarea class="x-input" id="rep-in" name="note" rows="3" maxlength="1000" required placeholder="For example a wrong year, a broken link, a missing author."{!! $errors->report->has('note') ? ' aria-invalid="true" aria-describedby="rep-in-err"' : '' !!}>{{ is_scalar(old('note')) ? old('note') : '' }}</textarea>
                                    <x-field-error name="note" id="rep-in" bag="report" />
                                </label>
                                {{-- For spam robots only: people never see or fill this field. --}}
                                <div class="x-hp" aria-hidden="true">
                                    <label for="rep-website">Leave this field empty</label>
                                    <input id="rep-website" name="website" type="text" value="" tabindex="-1" autocomplete="off">
                                </div>
                                <div class="x-row">
                                    <button class="btn btn-primary x-btn-sm" type="submit">Send the note</button>
                                    <a class="x-link" href="{{ route('database.show', $publication->slug) }}">Cancel</a>
                                </div>
                            </form>
                        </details>
                    </div>
                </div>
            </aside>
        </div>
    </div>
@endsection
