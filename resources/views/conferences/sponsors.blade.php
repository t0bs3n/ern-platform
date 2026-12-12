@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name.': Sponsors', 'description' => 'The sponsors of '.$conference->name.' by level.'])

@section('content')
    @if ($conference->status === \App\Models\Conference::UPCOMING)
        @include('conferences._upcoming-head', ['active' => 'sponsors'])
    @else
        @include('conferences._past-head', ['active' => 'sponsors'])
    @endif
    @php
        $sizes = ['host' => 'l', 'partner' => 'l', 'main' => 'l', 'sponsor' => 'm', 'supporter' => 's'];
        $groups = $conference->shownSponsors()->groupBy('level');
    @endphp
    <div class="container-ern content-wrap x-stack" role="tabpanel">
        <div class="x-cols">
            <div class="x-stack" style="gap:2rem">
                @foreach (\App\Models\ConferenceSponsor::LEVELS as $level => $label)
                    @if ($groups->has($level))
                        <div>
                            <h2 style="font-size:1.5rem;margin-bottom:.5rem">{{ $label }}</h2>
                            <div class="x-sprow">
                                @foreach ($groups[$level] as $sponsor)@include('conferences._sponsor', ['size' => $sizes[$level]])@endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h3 class="x-card-h">Where the logos appear</h3>
                    <ul class="x-small x-botlist">
                        <li>On this page, by level</li>
                        <li>In the band on the conference pages</li>
                        <li>In the program</li>
                        <li>On ERN Live during the conference</li>
                    </ul>
                    <p class="x-small x-muted" style="margin:0">Each logo links to the website of the sponsor.</p>
                </div>
                <div class="x-card">
                    <h3 class="x-card-h">Become a sponsor</h3>
                    <p class="x-small x-muted">Support the conference and reach esports researchers from around the world.</p>
                    <p class="x-small" style="margin:0">Write to <a href="mailto:{{ config('ern.conference_email') }}"><strong>{{ config('ern.conference_email') }}</strong></a></p>
                </div>
            </aside>
        </div>
    </div>
@endsection
