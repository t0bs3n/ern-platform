@extends('layouts.site', ['formerr' => 'sent', 'nav' => 'conferences', 'title' => $conference->name.': Submit an abstract', 'description' => $conference->name.': submit an abstract.'])

{{-- The Submit tab (R5-03). $state: form, preview, done or closed. Everything typed is view data of this one answer. --}}
@section('content')
    @include('conferences._upcoming-head', ['active' => 'submit'])
    <div class="container-ern content-wrap x-stack">
        <div class="x-cols">
            <div class="x-stack">
                @if ($state === 'done')
                    <div class="x-card" role="status">
                        <div class="x-success">
                            <x-icon name="check" />
                            <div>
                                <h2 class="x-card-h">Thank you, your abstract is submitted</h2>
                                <p style="margin-bottom:.5rem"><strong>{{ $done['title'] }}</strong></p>
                                <p class="x-small x-muted" style="margin:0">{{ $done['format'] }} · {{ $done['strand'] }}@if ($done['reference'] !== null) · Reference number {{ $done['reference'] }}@endif</p>
                            </div>
                        </div>
                        <p class="x-small" style="margin:1rem 0 0">We sent a confirmation to <strong>{{ $done['email'] }}</strong>. It holds the link to your submission page, where you follow the review.</p>
                    </div>
                @elseif ($state === 'closed')
                    <div class="x-card x-notice" role="status">
                        <x-icon name="clock" />
                        <div>
                            <strong>The deadline has passed.</strong>
                            <p class="x-small" style="margin:.125rem 0 0">Submissions for {{ $conference->name }} closed on {{ $window->deadlineText() }}.</p>
                        </div>
                    </div>
                    @if ($abstract !== null)
                        <div class="x-card">
                            <p class="x-small x-muted" style="margin-bottom:.75rem">Your text is still here, so that you can copy it. Nothing was stored.</p>
                            @include('conferences.submit._abstract', ['abstract' => $abstract, 'level' => 2])
                        </div>
                    @endif
                @elseif ($state === 'preview')
                    @include('conferences.submit._preview')
                @else
                    @include('conferences.submit._form')
                @endif
            </div>
            @include('conferences.submit._aside')
        </div>
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
