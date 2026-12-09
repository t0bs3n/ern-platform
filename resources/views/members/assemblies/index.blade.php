@extends('layouts.site', ['nav' => 'members', 'title' => 'General Assemblies'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('members') }}">Member area</a></li><li aria-current="page">General Assemblies</li></ol></nav>
                <h1>General Assemblies</h1>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack">
        @if ($upcoming->isEmpty() && $past->isEmpty())
            <div class="x-empty">No General Assembly has been called yet.</div>
        @endif

        @foreach ([['Upcoming', $upcoming], ['Past', $past]] as [$heading, $rows])
            @if ($rows->isNotEmpty())
                <div>
                    <h2 class="x-h2">{{ $heading }}</h2>
                    <ul class="x-list">
                        @foreach ($rows as $assembly)
                            <li class="x-item"><div class="x-item-row"><a class="x-item-main" href="{{ route('members.assemblies.show', $assembly->id) }}">
                                <span class="x-item-meta">{{ $assembly->dateText() }}, {{ $assembly->timeText() }}</span>
                                <span class="x-item-title">{{ $assembly->title }}</span>
                                <span class="x-item-by">{{ $assembly->formatLabel() }}@if ($assembly->isOpen()) · <span class="x-tag">{{ $assembly->memberStatusLabel() }}</span>@endif</span>
                            </a><span class="x-item-side"><x-icon name="arrow" /></span></div></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
    </div>
@endsection
