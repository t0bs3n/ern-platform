@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name.': Registration', 'description' => 'How to register for '.$conference->name.' at '.$conference->registration_host.'.'])

@section('content')
    @include('conferences._upcoming-head', ['active' => 'registration'])
    @php $host = $conference->registration_host; $opensOn = $conference->registration_opens_on; @endphp
    <div class="container-ern content-wrap x-stack" role="tabpanel">
        <div class="x-cols">
            <div class="x-stack">
                <div class="x-card">
                    <h2 style="font-size:1.375rem;margin-bottom:.75rem">Registration is handled by {{ $host }}</h2>
                    @if (count($facts) > 0)
                        <dl class="x-facts">
                            @foreach ($facts as $fact)
                                <div><dt>{{ $fact['label'] }}</dt><dd>{{ $fact['text'] }}</dd></div>
                            @endforeach
                        </dl>
                    @endif
                    <div class="x-row" style="margin-top:1.25rem">
                        @if ($conference->registrationIsOpen())
                            <a class="btn btn-primary" href="{{ $conference->registration_url }}" target="_blank" rel="noopener noreferrer">{{ $conference->registrationButtonText() }}<span class="x-vh"> (opens in a new tab)</span></a>
                        @else
                            <button type="button" class="btn btn-primary" disabled aria-disabled="true">{{ $conference->registrationButtonText() }}</button>
                            @if (filled($conference->registration_url) && $opensOn)
                                <span class="x-small x-muted">The button opens the registration page of {{ $host }} from {{ $opensOn->format('j F Y') }}.</span>
                            @else
                                <span class="x-small x-muted">The button will open the registration page of {{ $host }} when it is ready.</span>
                            @endif
                        @endif
                    </div>
                </div>
                <div class="x-card">
                    <h3 class="x-card-h">What happens where</h3>
                    <dl class="x-facts x-small">
                        <div><dt>On this site</dt><dd>Call for Abstracts, submission, review, program and your agenda</dd></div>
                        <div><dt>At {{ $host }}</dt><dd>Registration, payment and your receipt</dd></div>
                    </dl>
                </div>
            </div>
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h3 class="x-card-h">Questions about registration</h3>
                    <p class="x-small" style="margin:0">Write to <a href="mailto:{{ config('ern.conference_email') }}"><strong>{{ config('ern.conference_email') }}</strong></a>. We pass questions on payment to the team at {{ $host }}.</p>
                </div>
                <div class="x-card">
                    <h3 class="x-card-h">Remind me</h3>
                    <p class="x-small x-muted">The events calendar lists the dates of the conference.</p>
                    <a href="{{ route('events.index') }}" class="btn btn-outline x-btn-sm">Open the calendar</a>
                </div>
            </aside>
        </div>
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
