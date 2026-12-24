@extends('layouts.site', ['nav' => 'atlas', 'title' => $person->name.($works->currentPage() > 1 ? ', page '.$works->currentPage() : '')])

@php use App\Atlas\Topics; @endphp

@section('content')
    <div class="container-ern content-wrap x-stack x-atlas-part">
        @if ($member && session('status'))
            <div class="x-card" role="status"><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
        @endif
        <div>
            <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('atlas') }}">Atlas</a></li><li><a href="{{ route('atlas.people') }}">Who studies it?</a></li><li aria-current="page">Person</li></ol></nav>
            <h1>{{ $person->name }}</h1>
            @if (filled($person->institution))
                <p class="x-lead x-muted">{{ $person->institution }}</p>
            @endif
            <p><strong>{{ number_format($numbers['works']) }} works</strong>, {{ (int) round($numbers['recent'] / max(1, $numbers['works']) * 100) }}% since {{ $recent }}</p>
            <p><a class="btn btn-outline x-btn-sm" href="{{ route('atlas') }}#person-{{ $person->slug }}">Show it in the drawing</a></p>
            <p class="x-small x-muted">The number of works says nothing about quality. People with the same name can be mixed up.</p>
            <p class="x-small x-muted">Something is wrong? <a href="{{ route('atlas.report', ['person' => $person->slug]) }}">Report a problem</a>. Is this you? <a href="{{ route('atlas.report', ['person' => $person->slug, 'about' => 'objection']) }}">I do not want to be listed</a>.</p>
            @if ($member && $linked && $linked->id === $member->id)
                <p class="x-small">You are linked to this page. Members can open your researcher page from here. <a class="x-u" href="{{ route('members.profile') }}#my-atlas">Change it under My details</a></p>
            @elseif ($member && $linked)
                <p class="x-small"><a class="x-u" href="{{ route('members.show', $linked->slug) }}">Member of ERN: open the researcher page</a>@if ($member->researcher_id === null)<br>Is this you? This page is already linked to another member. Write to <a href="mailto:board@esportsresearch.net">board@esportsresearch.net</a>.@endif</p>
            @elseif ($member && $member->researcher_id === null)
                <p><a class="btn btn-outline x-btn-sm" href="{{ route('atlas.person.me', $person->slug) }}">This is me</a></p>
            @endif
        </div>
        <div class="x-atlas-about">
            @include('atlas._counts', ['title' => 'Main topics', 'rows' => $topics, 'label' => Topics::short(...), 'link' => fn ($one) => route('atlas.topic', $one)])
            @if ($people->isNotEmpty())
                <section>
                    <h2 class="x-atlas-h">Publishes with</h2>
                    <ul class="x-atlas-counts">
                        @foreach ($people as $other)
                            <li><a href="{{ route('atlas.person', $other->slug) }}">{{ $other->name }}@if (filled($other->institution))<small>{{ $other->institution }}</small>@endif</a><span class="x-muted">{{ number_format($other->here) }}<span class="x-vh"> {{ $other->here === 1 ? 'work' : 'works' }} together</span></span></li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
        <section>
            <h2 class="x-atlas-h">Works</h2>
            @include('atlas._works')
        </section>
        @include('atlas._plain')
    </div>
@endsection
