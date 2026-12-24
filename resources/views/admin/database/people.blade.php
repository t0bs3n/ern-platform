@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'People | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'people'])
    <div>
        <h2 class="x-h2">People in the atlas</h2>
        <nav class="x-chips" aria-label="Lists of people" style="margin-bottom:1rem">
            <a class="x-chip" href="{{ route('admin.database.people', ['list' => 'check']) }}"{!! $q === '' && $list === 'check' ? ' aria-current="page"' : '' !!}>To check ({{ number_format($counts['check']) }})</a>
            <a class="x-chip" href="{{ route('admin.database.people', ['list' => 'all']) }}"{!! $q === '' && $list === 'all' ? ' aria-current="page"' : '' !!}>All people ({{ number_format($counts['all']) }})</a>
        </nav>
        <form method="GET" action="{{ route('admin.database.people') }}" class="x-filters" role="search" style="margin-bottom:.5rem">
            <label class="x-select" for="people-q"><span>Find a person</span>
                <input id="people-q" name="q" type="search" value="{{ $q }}" maxlength="200" autocomplete="off">
            </label>
            <button class="btn btn-primary x-btn-sm" type="submit">Find</button>
        </form>
        <p class="x-small x-muted">A search looks through everybody, also people who do not want to be listed. The comparison of names does not find names in other scripts (Arabic, Chinese, Greek, Hebrew, Japanese, Korean and more) in Latin letters, and not every other spelling. Search for the other spelling too.</p>

        @if ($q === '' && $list === 'check' && $people->isNotEmpty())
            <p class="x-small">These names fit somebody who does not want to be listed. They stay hidden until you decide.</p>
        @endif
        @if ($people->isEmpty())
            <div class="x-empty">{{ $q === '' && $list === 'check' ? 'Nobody waits for a check.' : 'No person matches.' }}</div>
        @else
            <p class="x-small x-muted">{{ number_format($people->total()) }} {{ $people->total() === 1 ? 'person' : 'people' }}</p>
            <ul class="x-list">
                @foreach ($people as $person)
                    <li class="x-item x-slim">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-title" style="font-size:.9375rem">{{ $person->name }}</span>
                                <span class="x-item-by">{{ implode(' · ', array_filter([$person->institution, \App\Atlas\PeopleDesk::number($person->publications_count + $person->abstracts_count)])) }}</span>
                            </div>
                            <div class="x-row">
                                @include('admin.database._person-tag', ['person' => $person, 'public' => in_array($person->id, $public, true)])
                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.people.show', $person->id) }}">Open<span class="x-vh"> {{ $person->name }}</span></a>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($people->hasPages())
                <nav class="news-pagination" aria-label="Pages of people">
                    @if (! $people->onFirstPage())<a class="page-numbers" href="{{ $people->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $people->currentPage() }}</span>
                    @if ($people->hasMorePages())<a class="page-numbers" href="{{ $people->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
    </div>
@endsection
