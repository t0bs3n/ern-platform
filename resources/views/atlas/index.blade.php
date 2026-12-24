@extends('layouts.site', ['nav' => 'atlas', 'title' => 'Atlas of esports research', 'description' => 'Who studies what in esports, where they do it, and which questions hardly anyone has asked.'])

@php
    use App\Atlas\Countries;
    use App\Atlas\D3;
    use App\Atlas\Topics;
@endphp

@if ($build !== null)
    @push('head')
        <script src="{{ D3::scriptUrl() }}" defer></script>
        <script src="{{ asset('js/atlas.js') }}?v={{ @filemtime(public_path('js/atlas.js')) ?: 0 }}" defer></script>
    @endpush
@endif

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <h1>Atlas of esports research</h1>
                <p>Who studies what in esports, where they do it, and which questions hardly anyone has asked.</p>
                <div class="x-atlas-acts">
                    <button type="button" class="btn btn-primary" id="atlas-tour" hidden>Show me around</button>
                    <a class="btn btn-outline" href="#about-the-data">About the data</a>
                </div>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack" style="padding-top:1.5rem">
        @if ($reviewed < $works)
            <p class="x-atlas-note">{{ number_format($reviewed) }} of {{ number_format($works) }} works are reviewed so far. Expect mistakes, duplicates and gaps in the rest. Tell us what you find: <a href="{{ route('atlas.report') }}">report a problem</a>.</p>
        @endif

        @if ($build !== null)
            {{-- Shown by js/atlas.js, which draws into it. Without scripts the list below is the page. --}}
            <section class="x-atlas" id="atlas" aria-label="The drawings" hidden
                data-meta="{{ route('atlas.data', [$build, 'meta.json'], false) }}" data-works="{{ route('atlas.data', [$build, 'works.json'], false) }}"
                data-links="{{ route('atlas.data', [$build, 'links.json'], false) }}" data-size="{{ $size }}">
                <div class="x-atlas-tabs" id="atlas-tabs" role="group" aria-label="Questions">
                    <button type="button" data-view="topics" aria-pressed="true"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="8" cy="9" r="5"/><circle cx="17" cy="15" r="4"/><circle cx="17" cy="5.5" r="2"/></svg><span><b>What is studied?</b><small>Topics, themes, single works</small></span></button>
                    <button type="button" data-view="people" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-4 3-6 6.5-6s6.5 2 6.5 6M16 5a3.5 3.5 0 0 1 0 6.5M18 14.5c2.2.8 3.5 2.7 3.5 5.5"/></svg><span><b>Who studies it?</b><small>People and their co-authors</small></span></button>
                    <button type="button" data-view="world" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/></svg><span><b>Where?</b><small>Countries and partners</small></span></button>
                    <button type="button" data-view="gaps" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/><path d="M14 14h6v6h-6z" stroke-dasharray="2.5 2.5"/></svg><span><b>What is missing?</b><small>Combinations few have studied</small></span></button>
                </div>
                <div class="x-atlas-find">
                    <div class="x-chips x-atlas-chips" id="atlas-chips" role="group" aria-label="Filters"></div>
                    <div class="x-atlas-search">
                        <input class="x-input" id="atlas-q" type="search" placeholder="Search a topic, person, country or word" autocomplete="off" role="combobox"
                            aria-expanded="false" aria-autocomplete="list" aria-controls="atlas-found" aria-label="Search the atlas">
                        <ul id="atlas-found" role="listbox" aria-label="Suggestions" hidden></ul>
                    </div>
                </div>
                <div class="x-atlas-top">
                    <h2 id="atlas-crumb" tabindex="-1">What is studied?</h2>
                    <p id="atlas-hint"></p>
                </div>
                <div class="x-atlas-app">
                    <div class="x-atlas-draw">
                        <div class="x-atlas-stage" id="atlas-stage">
                            <svg id="atlas-svg" role="group" aria-labelledby="atlas-crumb" aria-describedby="atlas-keys"></svg>
                            <p class="x-vh" id="atlas-keys">The arrow keys go from circle to circle. Enter opens one.</p>
                            <div class="x-atlas-gaps" id="atlas-gaps" hidden></div>
                            <div class="x-atlas-zoom" id="atlas-zoom" hidden>
                                <button type="button" id="atlas-in" aria-label="Zoom in">+</button>
                                <button type="button" id="atlas-out" aria-label="Zoom out">−</button>
                                <button type="button" id="atlas-all" aria-label="Show everything">⤢</button>
                            </div>
                            <div class="x-atlas-load" id="atlas-load"><b>Loading the atlas</b><span class="x-atlas-bar" aria-hidden="true"><i id="atlas-bar"></i></span><span id="atlas-got"></span></div>
                        </div>
                        <p class="x-atlas-key" id="atlas-key"></p>
                        <div class="x-atlas-time" id="atlas-time" role="group" aria-label="Years" hidden>
                            {{-- The two fields do the same by keyboard. --}}
                            <svg id="atlas-years" role="img" aria-label="Works per year. Drag to choose years."></svg>
                            <div class="x-atlas-years">
                                <button type="button" class="btn btn-outline x-btn-sm" id="atlas-play">Play the years</button>
                                <label for="atlas-from">From year</label><input class="x-input" type="number" id="atlas-from" inputmode="numeric" step="1">
                                <label for="atlas-to">To year</label><input class="x-input" type="number" id="atlas-to" inputmode="numeric" step="1">
                                <button type="button" class="btn btn-outline x-btn-sm" id="atlas-allyears" hidden>All years</button>
                            </div>
                        </div>
                    </div>
                    <div class="x-atlas-panel" id="atlas-panel" role="region" aria-label="Details"></div>
                </div>
                <p class="x-vh" id="atlas-said" role="status"></p>
                <div class="x-atlas-guide" id="atlas-guide" role="dialog" aria-label="Guided tour" hidden></div>
                <div class="x-atlas-tip" id="atlas-tip" aria-hidden="true"></div>
            </section>
            <p class="x-empty" id="atlas-gone" role="alert" hidden></p>
        @else
            <p class="x-empty">The drawings are being made. Try again in a few minutes.</p>
        @endif

        <section id="atlas-list">
            <h2 class="x-atlas-h">The topics</h2>
            <p>What researchers study, with the number of works. A work can have several topics.</p>
            <ul class="x-atlas-topics">
                @foreach (Topics::keys() as $key)
                    <li>
                        <h3><a href="{{ route('atlas.topic', $key) }}">{{ Topics::label($key) }}</a></h3>
                        <p class="x-small x-muted">{{ number_format($topics[$key] ?? 0) }} {{ (int) ($topics[$key] ?? 0) === 1 ? 'work' : 'works' }}</p>
                        <p>{{ Topics::about($key) }}</p>
                    </li>
                @endforeach
            </ul>
            <h2 class="x-atlas-h" style="margin-top:2rem">More of the atlas</h2>
            <p><a href="{{ route('atlas.people') }}">Who studies it?</a> People and their co-authors.</p>
            <p><a href="{{ route('atlas.gaps') }}">What is missing?</a> Combinations few have studied.</p>
            @if ($countries->isNotEmpty())
                <h3 style="font-size:1.0625rem">The countries</h3>
                <ul class="x-atlas-counts x-atlas-wide">
                    @foreach ($countries as $code => $n)
                        <li><a href="{{ route('atlas.country', strtolower($code)) }}">{{ Countries::label($code) }}</a><span class="x-muted">{{ number_format($n) }}<span class="x-vh"> {{ (int) $n === 1 ? 'work' : 'works' }}</span></span></li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section id="about-the-data">
            <h2 class="x-atlas-h">About the data</h2>
            <div class="x-atlas-about">
                <div class="x-card">
                    <h3>The works</h3>
                    <p>{{ number_format($works) }} works from the ERN literature database. It brings together the former ERN site, OpenAlex, Crossref, OpenAIRE, CiNii, DOAJ, Europe PMC, ERIC, HAL, DataCite, Semantic Scholar, arXiv and NVA.@if ($abstracts) The number includes {{ number_format($abstracts) }} {{ $abstracts === 1 ? 'abstract' : 'abstracts' }} from ERN conferences, which the Database does not count.@endif</p>
                </div>
                <div class="x-card">
                    <h3>Sorted by machine</h3>
                    <p>Topics, themes and methods come from words in titles, abstracts and keywords, checked in samples. {{ $withTopic }}% of the works have a topic, {{ $withMethod }}% a recognized method, {{ $withCountry }}% a known country. {{ number_format($reviewed) }} works are reviewed.@if ($reviewed < $works) The others were found by machine and still wait for a review.@endif Works that looked doubtful are left out.</p>
                </div>
                <div class="x-card">
                    <h3>Not a ranking</h3>
                    <p>The number of works says nothing about quality. Theses, preprints and conference abstracts count too, people with the same name can be mixed up, and research outside the open indexes is missing. Something missing or wrong, or do you not want to be listed? <a href="{{ route('atlas.report') }}">Report a mistake or a missing work</a>.</p>
                </div>
            </div>
        </section>
    </div>
@endsection
