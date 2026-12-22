@extends('layouts.site', ['formerr' => 'sent', 'nav' => 'conferences', 'title' => $conference->name.': Submit an abstract', 'description' => $conference->name.': submit an abstract.'])

{{-- The Submit tab (R5-03). $state: form, preview, done, saved (R5-04), closed or not-here (R1-64). Everything typed is view data of this one answer. --}}
@section('content')
    @include('conferences._upcoming-head', ['active' => 'submit'])
    <div class="container-ern content-wrap x-stack">
        <div class="x-cols">
            <div class="x-stack">
                @if ($state === 'done')
                    @include('conferences.submit._done')
                @elseif ($state === 'saved')
                    <div class="x-card" role="status">
                        <div class="x-success">
                            <x-icon name="check" />
                            <div>
                                <h2 class="x-card-h">Your draft is saved</h2>
                                <p class="x-small" style="margin:0">Saved at {{ $saved['time'] }}. We sent a link to <strong>{{ $saved['email'] }}</strong>. You can close this page. The link brings you back to your draft until the deadline on {{ $saved['deadline'] }}.</p>
                            </div>
                        </div>
                    </div>
                @elseif ($state === 'not-here')
                    @include('conferences.submit._not-here')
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
                    @include('conferences.submit._preview', ['action' => route('conferences.submit.send', $conference)])
                @else
                    @include('conferences.submit._form', ['action' => route('conferences.submit.send', $conference)])
                @endif
            </div>
            {{-- The aside describes the form of this site, so it stays away when there is none. --}}
            @if ($state !== 'not-here')
                @include('conferences.submit._aside')
            @endif
        </div>
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
