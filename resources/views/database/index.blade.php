@extends('layouts.site', ['nav' => 'database', 'title' => 'Esports Research Database', 'description' => 'Journal articles, books and reports on esports.'])

@php
    use App\Atlas\Topics;
    use App\Models\Publication;
    use App\Search\PublicationQuery;
    $params = $query->toParams() + ($query->sort !== 'new' ? ['sort' => $query->sort] : []);
    $words = $query->words();
    $active = ! $query->isEmpty();
@endphp

@push('head')
    <link rel="alternate" type="application/rss+xml" title="ERN Database: {{ $query->label() }}" href="{{ route('feed.database', \Illuminate\Support\Arr::except($query->toParams(), 'new')) }}">
@endpush

@section('content')
    @include('database._header', ['tab' => 'search'])
    <div class="container-ern content-wrap x-stack" style="padding-top:1.25rem">
        <form method="GET" action="{{ route('database.index') }}" class="x-stack" style="gap:.875rem" role="search">
            <div class="x-search">
                <x-icon name="search" />
                <label class="x-vh" for="db-q">Search the database</label>
                <input id="db-q" name="q" type="search" value="{{ $query->q }}" maxlength="{{ PublicationQuery::MAX_WORDS_LENGTH }}" placeholder="Title, author, journal or topic" autocomplete="off">
            </div>

            <nav class="x-chips" aria-label="Type of entry">
                @foreach (['all' => 'Everything'] + array_map(fn ($group) => $group[1], PublicationQuery::TYPE_GROUPS) as $value => $label)
                    @php $chipParams = array_filter(array_merge($params, ['type' => $value === 'all' ? '' : $value]), fn ($v) => $v !== ''); @endphp
                    <a class="x-chip" href="{{ route('database.index', $chipParams) }}"{!! $query->type === $value ? ' aria-current="page"' : '' !!}>{{ $label }}</a>
                @endforeach
            </nav>
            @if ($query->type !== 'all')
                <input type="hidden" name="type" value="{{ $query->type }}">
            @endif

            <details class="x-details x-card" style="padding:1rem 1.25rem" @if ($query->filterCount() > 0) open @endif>
                <summary>{{ 'More filters'.($query->filterCount() > 0 ? ' ('.$query->filterCount().' on)' : '') }}</summary>
                <div class="x-filters" style="margin-top:.75rem">
                    <label class="x-select" for="db-topic"><span>Topic</span>
                        <select id="db-topic" name="topic">
                            <option value="">All topics</option>
                            @if ($query->earlierTopic())
                                <option value="{{ $query->topic }}" selected>{{ $query->topicLabel() }}</option>
                            @endif
                            @foreach ($topics as $topic => $n)
                                <option value="{{ $topic }}" @selected($query->topic === $topic)>{{ Topics::label($topic) }} ({{ $n }})</option>
                            @endforeach
                        </select>
                    </label>
                    @if ($query->topic !== null || $query->theme !== null)
                        <label class="x-select" for="db-theme"><span>Theme</span>
                            <select id="db-theme" name="theme">
                                <option value="">All themes</option>
                                @foreach ($themes as $group => $list)
                                    <optgroup label="{{ $group }}">
                                        @foreach ($list as $theme => $n)
                                            <option value="{{ $theme }}" @selected($query->theme === $theme)>{{ Topics::themeLabel($theme) }} ({{ $n }})</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label class="x-select" for="db-years"><span>Years</span>
                        <select id="db-years" name="years">
                            <option value="">All years</option>
                            @foreach (PublicationQuery::YEARS as $key => [, , $label])
                                <option value="{{ $key }}" @selected($query->years === $key)>{{ ucfirst($label) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="x-select" for="db-lang"><span>Language</span>
                        <select id="db-lang" name="lang">
                            <option value="">All languages</option>
                            @foreach ($languages as $code => $n)
                                <option value="{{ $code }}" @selected($query->language === $code)>{{ Publication::LANGUAGES[$code] ?? strtoupper($code) }} ({{ $n }})</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="x-select" for="db-author"><span>Author</span>
                        <input id="db-author" name="author" type="search" value="{{ $query->author }}" maxlength="{{ PublicationQuery::MAX_AUTHOR_LENGTH }}" placeholder="Surname" autocomplete="off">
                    </label>
                    <label class="x-check" for="db-oa"><input type="checkbox" id="db-oa" name="oa" value="1" @checked($query->openAccess)><span>Open access only</span></label>
                    <label class="x-check" for="db-reviewed"><input type="checkbox" id="db-reviewed" name="reviewed" value="1" @checked($query->reviewed)><span>Reviewed works only</span></label>
                    @if ($member)
                        <label class="x-check" for="db-new"><input type="checkbox" id="db-new" name="new" value="1" @checked($query->new)><span><x-icon name="lock" /> New since {{ $newSince->format('j F') }}</span></label>
                    @endif
                </div>
                @if ($query->topic === null && $query->theme === null)
                    <p class="x-small x-muted" style="margin:.75rem 0 0">Choose a topic and press “Search” to see its themes.</p>
                @endif
            </details>

            <div class="x-filters x-between">
                <label class="x-select" for="db-sort"><span>Sort by</span>
                    <select id="db-sort" name="sort">
                        <option value="new" @selected($query->sort === 'new')>{{ $words ? 'Best match' : 'Newest first' }}</option>
                        <option value="old" @selected($query->sort === 'old')>Oldest first</option>
                    </select>
                </label>
                <button class="btn btn-primary" type="submit">Search</button>
            </div>
        </form>

        <div class="x-stack" style="gap:.875rem">
            <p class="x-filterline" aria-live="polite">
                <span>{{ ($active ? number_format($found).' of '.number_format($total).' entries' : 'All '.number_format($total).' entries').($query->author !== '' ? ' by '.$query->author : '') }}@if ($foundReviewed === 0), none of them reviewed yet @elseif ($foundReviewed !== null && $foundReviewed < $found), <a href="{{ route('database.index', $params + ['reviewed' => 1]) }}">{{ number_format($foundReviewed) }} of them reviewed</a>@endif</span>
                @if ($active)
                    <span class="x-row">
                        @include('database._save_search')
                        <a class="x-link" href="{{ route('database.index') }}">Clear search and filters</a>
                    </span>
                @endif
            </p>

            @if (session('search_status') && session('status'))
                <p id="save-search" class="x-small" role="status" style="margin:0">{{ session('status') }}</p>
            @endif

            @if ($results->isEmpty())
                <div class="x-empty">Nothing found. Try another word or remove a filter.</div>
            @else
                @include('database._browser_note')
                <ul class="x-list">
                    @foreach ($results as $publication)
                        @include('database._row', ['publication' => $publication, 'words' => $words, 'member' => $member, 'newSince' => $newSince])
                    @endforeach
                </ul>
                @if ($nextMore !== null)
                    <div style="text-align:center"><a class="btn btn-outline" href="{{ route('database.index', $params + ['more' => $nextMore]) }}#pub-{{ $results->last()->id }}">Show {{ $nextCount }} more</a></div>
                @endif
            @endif
        </div>

        <p class="x-small x-muted" style="margin:0">A publication opens in place with its summary and citation.</p>
        <details class="x-details x-card" style="padding:1rem 1.25rem">
            <summary>What is in the database, and how current it is</summary>
            <dl class="x-facts x-small" style="margin-top:.75rem">
                <div><dt>Holds</dt><dd>{{ number_format($total) }} publications.</dd></div>
                <div><dt>Comes from</dt><dd>New articles are found through Crossref, OpenAlex and PubMed and checked by the Database Lead before they appear.@if ($unreviewed) Works marked “Not reviewed yet” come from the ERN literature database: they were found by machine, and no person has checked them.@endif</dd></div>
                <div><dt>Coverage</dt><dd>Esports research, mostly in English. It is a selection, not a complete record of the field.</dd></div>
                @if ($lastUpdated)
                    <div><dt>Last updated</dt><dd>{{ \Illuminate\Support\Carbon::parse($lastUpdated)->format('j F Y') }}</dd></div>
                @endif
                <div><dt>Found a mistake?</dt><dd>Open the page of the entry and choose “Report a problem with this entry”.</dd></div>
            </dl>
        </details>
    </div>
@endsection
