@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Queue | Database | Admin area'])

@php use App\Atlas\Topics; use App\Models\Publication; use App\Models\PublicationCandidate; @endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'queue'])
    <div>
        <h2 class="x-h2">Found automatically, waiting for a check</h2>
        <p class="x-small x-muted" style="margin:-.5rem 0 1rem">From Crossref, OpenAlex and PubMed. Published entries appear in the database.</p>
        @if ($waiting->isEmpty())
            <div class="x-empty">No articles wait for a check.</div>
        @else
            <p class="x-small x-muted">{{ $waiting->total() }} {{ $waiting->total() === 1 ? 'article waits' : 'articles wait' }} for a check{{ $waiting->hasPages() ? ', page '.$waiting->currentPage().' of '.$waiting->lastPage() : '' }}</p>
            <ul class="x-list">
                @foreach ($waiting as $candidate)
                    @php $topicKeys = $candidate->publication !== null && $candidate->publication->status !== Publication::MERGED ? $candidate->publication->topicKeys() : []; $suggestedTopic = $candidate->suggestedTopics()[0] ?? null; @endphp
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            @include('admin.database._candidate', ['candidate' => $candidate])
                            <div class="x-stack" style="gap:.5rem">
                                @if (isset($inReview[$candidate->doi ?? '']))
                                    <p class="x-small" style="margin:0">This work waits in the review list. <a href="{{ route('admin.database.review', ['list' => 'unclear', 'q' => $candidate->doi]) }}">Open it there<span class="x-vh">: {{ $candidate->title }}</span></a></p>
                                @elseif (isset($sameTitle[$candidate->id]))
                                    @include('admin.database._same-title', ['entry' => $sameTitle[$candidate->id]])
                                @endif
                                <form class="x-row" method="POST" action="{{ route('admin.database.queue.publish', ['candidate' => $candidate] + $pages) }}">
                                    @csrf
                                    @if ($topicKeys !== [])
                                        {{-- Published before and undone: its topics stay as they are. --}}
                                        <span class="x-small">Topics: {{ implode(', ', array_map(Topics::short(...), $topicKeys)) }}</span>
                                    @else
                                        <label class="x-select" for="q-topic-{{ $candidate->id }}"><span>Topic</span>
                                            <select id="q-topic-{{ $candidate->id }}" name="topic">
                                                <option value="">Choose a topic</option>
                                                @foreach (Topics::keys() as $key)
                                                    <option value="{{ $key }}" @selected($key === $suggestedTopic)>{{ Topics::label($key) }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    @endif
                                    <button class="btn btn-primary x-btn-sm" type="submit">Publish<span class="x-vh">: {{ $candidate->title }}</span></button>
                                </form>
                                <div class="x-row">
                                    <form method="POST" action="{{ route('admin.database.queue.reject', ['candidate' => $candidate] + $pages) }}">
                                        @csrf
                                        <button class="btn btn-outline x-btn-sm" type="submit">Not esports<span class="x-vh">: {{ $candidate->title }}</span></button>
                                    </form>
                                    <a class="x-link" href="{{ route('admin.database.queue.check', ['candidate' => $candidate] + $pages) }}">Check and edit before publishing<span class="x-vh">: {{ $candidate->title }}</span></a>
                                </div>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($waiting->hasPages())
                <nav class="news-pagination" aria-label="Queue pages">
                    @if (! $waiting->onFirstPage())<a class="page-numbers" href="{{ $waiting->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $waiting->currentPage() }}</span>
                    @if ($waiting->hasMorePages())<a class="page-numbers" href="{{ $waiting->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif

        @if ($decided->isNotEmpty())
            <h2 class="x-h2" style="margin-top:2rem">Decided in the last 7 days</h2>
            <ul class="x-list">
                @foreach ($decided as $candidate)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">{{ trim(explode(',', $candidate->venue)[0]) }} · {{ $candidate->year }}</span>
                                <span class="x-item-title" style="font-size:.9375rem">{{ $candidate->title }}</span>
                                <span class="x-item-by">{{ $candidate->authors }}</span>
                            </div>
                            <div class="x-row">
                                @if ($candidate->status === PublicationCandidate::PUBLISHED)
                                    <span class="x-tag"><x-icon name="check" />Published</span>
                                @elseif ($candidate->status === PublicationCandidate::DUPLICATE)
                                    <span class="x-tag x-grey">Already in the database</span>
                                @else
                                    <span class="x-tag x-grey">Not esports, discarded</span>
                                @endif
                                @if ($candidate->publication_id && $candidate->status !== PublicationCandidate::REJECTED)
                                    <a class="x-link" href="{{ route('admin.database.edit', $candidate->publication_id) }}">Edit the entry<span class="x-vh">: {{ $candidate->title }}</span></a>
                                @endif
                                <form method="POST" action="{{ route('admin.database.queue.undo', ['candidate' => $candidate] + $pages) }}">
                                    @csrf
                                    <button class="x-link" type="submit">Undo<span class="x-vh">: {{ $candidate->title }}</span></button>
                                </form>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($decided->hasPages())
                <nav class="news-pagination" aria-label="Decided pages">
                    @if (! $decided->onFirstPage())<a class="page-numbers" href="{{ $decided->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $decided->currentPage() }}</span>
                    @if ($decided->hasMorePages())<a class="page-numbers" href="{{ $decided->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif

        @include('admin.database._classifier-status', ['classifier' => $classifier])

        @include('admin.database._search-status', ['sources' => $search])
    </div>
@endsection
