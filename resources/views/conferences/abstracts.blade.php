@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name.': Abstracts and talks', 'description' => 'The abstracts and talks of '.$conference->name.': search the titles, authors, keywords and the full text.'])

@section('content')
    @use('App\Support\Highlight')
    @php
        $total = $abstractCount;
        $words = $filters['words'];
        $listUrl = route('conferences.show', [$conference, 'abstracts']);
    @endphp
    @include('conferences._past-head', ['active' => 'abstracts'])
    <div class="container-ern content-wrap x-stack" role="tabpanel" data-conference-zone="{{ $conference->timezone }}">
        <h2 class="x-vh">Abstracts and talks of {{ $conference->name }}</h2>
        <p class="x-muted x-lead" style="margin:0">All {{ $total }} entries of the printed book. Open an entry to read the abstract, watch the talk and follow its references.</p>
        <form method="GET" action="{{ $listUrl }}" class="x-stack" style="gap:1rem" data-live-filter>
            <div class="x-search">
                <x-icon name="search" />
                <label class="x-vh" for="book-q">Search the Book of Abstracts</label>
                <input id="book-q" name="q" type="search" value="{{ $filters['q'] }}" maxlength="{{ \App\Teaching\TranscriptSearch::QUERY_MAX }}" placeholder="Search titles, authors, keywords and the full text" autocomplete="off">
            </div>
            @if ($filters['keyword'] !== '')
                <input type="hidden" name="keyword" value="{{ $filters['keyword'] }}">
            @endif
            <div class="x-chips" role="group" aria-label="Filter the entries">
                @if ($onlineCount > 0 || $dayCounts !== [])
                    <label class="x-chip" for="book-day-all"><input type="radio" id="book-day-all" name="day" value="" @checked($filters['day'] === '')> All days</label>
                    @foreach ($dayCounts as $date => $count)
                        <label class="x-chip" for="book-day-{{ $date }}"><input type="radio" id="book-day-{{ $date }}" name="day" value="{{ $date }}" @checked($filters['day'] === $date)> {{ \Illuminate\Support\Carbon::parse($date)->format('D j M') }} ({{ $count }})</label>
                    @endforeach
                    @if ($onlineCount > 0)
                    <label class="x-chip" for="book-day-online"><input type="radio" id="book-day-online" name="day" value="online" @checked($filters['day'] === 'online')> Pre-recorded ({{ $onlineCount }})</label>
                    @endif
                    <span class="x-chip-sep" aria-hidden="true"></span>
                @endif
                <label class="x-chip" for="book-video"><input type="checkbox" id="book-video" name="video" value="1" @checked($filters['video'])> With video ({{ $videoCount }})</label>
                <button class="btn btn-outline x-btn-sm" type="submit" data-live-filter-hide>Show</button>
            </div>
        </form>
        <p class="x-filterline" aria-live="polite">
            <span>{{ $active ? $list->count().' of '.$total.' entries' : 'All '.$total.' entries' }}@if ($filters['keyword'] !== '') with the keyword “{{ $filters['keyword'] }}”@endif</span>
            @if ($active)
                <a class="x-link" href="{{ $listUrl }}">Clear all filters</a>
            @endif
        </p>
        @if ($list->isEmpty())
            <div class="x-empty">Nothing found. Try another word.</div>
        @else
            <ul class="x-list">
                @foreach ($list as $abstract)
                    <li class="x-item">
                        <div class="x-item-row">
                            <a class="x-item-main" href="{{ url('conferences/'.$conference->slug.'/abstracts/'.$abstract->id) }}">
                                <span class="x-item-meta">{{ $lines[$abstract->id] ?? $abstract->formatLabel() }}</span>
                                <span class="x-item-title">{{ Highlight::mark((string) $abstract->title, $words) }}</span>
                                <span class="x-item-by">{{ Highlight::mark((string) $abstract->byline, $words) }}</span>
                                @if ($abstract->format === 'panel' || $abstract->showsRecording() || $abstract->showsRecordingSoon())
                                    <span class="x-item-tags">
                                        @if ($abstract->format === 'panel')<span class="x-tag x-grey">Panel</span>@endif
                                        @if ($abstract->showsRecording())<span class="x-tag"><x-icon name="video" />Video</span>@elseif ($abstract->showsRecordingSoon())<span class="x-tag x-grey">Video in preparation</span>@endif
                                    </span>
                                @endif
                            </a>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
