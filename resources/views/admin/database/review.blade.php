@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Review | Database | Admin area'])

@php
    use App\Atlas\Topics;
    use App\Database\ReviewList;
    use App\Models\Publication;
    $pages = array_filter(['page' => $works->currentPage(), 'decided' => $decided->currentPage()], fn ($page) => $page > 1);
@endphp

@section('panel')
    @include('admin.database._nav', ['part' => 'review'])
    <div>
        <h2 class="x-h2">Works waiting for a review</h2>
        <p class="x-small x-muted" style="margin:-.5rem 0 1rem">From the literature database. Decide for each work whether it belongs in the database, and correct its topics in the same step.</p>
        <nav class="x-chips" aria-label="Review lists" style="margin-bottom:1rem">
            <a class="x-chip" href="{{ route('admin.database.review', ['list' => 'unclear']) }}"{!! $filters['list'] === 'unclear' ? ' aria-current="page"' : '' !!}>Unclear, hidden ({{ number_format($counts['unclear']) }})</a>
            <a class="x-chip" href="{{ route('admin.database.review', ['list' => 'open']) }}"{!! $filters['list'] === 'open' ? ' aria-current="page"' : '' !!}>Not reviewed yet, public ({{ number_format($counts['open']) }})</a>
        </nav>
        <form method="GET" action="{{ route('admin.database.review') }}" class="x-filters" role="search" style="margin-bottom:1rem">
            <input type="hidden" name="list" value="{{ $filters['list'] }}">
            <label class="x-select" for="rev-q"><span>Find</span>
                <input id="rev-q" name="q" type="search" value="{{ $filters['q'] }}" maxlength="200" placeholder="Title, author, journal or DOI" autocomplete="off">
            </label>
            <label class="x-select" for="rev-topic"><span>Topic</span>
                <select id="rev-topic" name="topic">
                    <option value="">All</option>
                    <option value="{{ ReviewList::NO_TOPIC }}" @selected($filters['topic'] === ReviewList::NO_TOPIC)>Not sorted yet</option>
                    @foreach (Topics::keys() as $key)
                        <option value="{{ $key }}" @selected($filters['topic'] === $key)>{{ Topics::label($key) }}</option>
                    @endforeach
                </select>
            </label>
            <label class="x-select" for="rev-type"><span>Type</span>
                <select id="rev-type" name="type">
                    <option value="">All</option>
                    @foreach (Publication::TYPES as $key => $label)
                        <option value="{{ $key }}" @selected($filters['type'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="x-select" for="rev-year"><span>Year</span>
                <input id="rev-year" name="year" type="text" inputmode="numeric" maxlength="4" size="6" value="{{ $filters['year'] }}" autocomplete="off">
            </label>
            <button class="btn btn-primary x-btn-sm" type="submit">Find</button>
        </form>

        @if ($counts[$filters['list']] === 0)
            <div class="x-empty">No works wait for a review.</div>
        @elseif ($works->isEmpty())
            <div class="x-empty">No work matches.</div>
        @else
            <p class="x-small x-muted">{{ number_format($works->total()) }} {{ $works->total() === 1 ? 'work' : 'works' }}</p>
            <ul class="x-list">
                @foreach ($works as $work)
                    @include('admin.database._review-work', ['work' => $work, 'action' => route('admin.database.review.decide', [$work->id] + $query + $pages)])
                @endforeach
            </ul>
            @if ($works->hasPages())
                <nav class="news-pagination" aria-label="Review pages">
                    @if (! $works->onFirstPage())<a class="page-numbers" href="{{ $works->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $works->currentPage() }}</span>
                    @if ($works->hasMorePages())<a class="page-numbers" href="{{ $works->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif

        @if ($decided->isNotEmpty())
            <h2 class="x-h2" style="margin-top:2rem">Decided in the last 7 days</h2>
            <ul class="x-list">
                @foreach ($decided as $work)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">{{ $work->typeLabel() }} · {{ $work->year }}</span>
                                <span class="x-item-title" style="font-size:.9375rem">{{ $work->title }}</span>
                                <span class="x-item-by">{{ $work->authors }}</span>
                            </div>
                            <div class="x-row">
                                @if ($work->review === Publication::REVIEWED)
                                    <span class="x-tag"><x-icon name="check" />Belongs</span>
                                @else
                                    <span class="x-tag x-grey">{{ $work->review === Publication::OUT ? 'Does not belong' : 'Unclear' }}</span>
                                @endif
                                <a class="x-link" href="{{ route('admin.database.edit', $work) }}">Edit the entry<span class="x-vh">: {{ $work->title }}</span></a>
                                <form method="POST" action="{{ route('admin.database.review.undo', [$work->id] + $query + $pages) }}">
                                    @csrf
                                    <input type="hidden" name="seen" value="{{ ReviewList::stamp($work) }}">
                                    <button class="x-link" type="submit">Undo<span class="x-vh">: {{ $work->title }}</span></button>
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
    </div>
@endsection
