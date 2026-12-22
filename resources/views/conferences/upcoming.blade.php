@extends('layouts.site', ['nav' => 'conferences', 'title' => $conference->name.': Call for Abstracts', 'description' => $conference->name.': '.$conference->theme])

@section('content')
    @include('conferences._upcoming-head', ['active' => 'call'])
    @if (count($sections) > 1)
        <x-subnav :items="$sections" />
    @endif
    <div class="container-ern content-wrap x-stack">
        <div class="x-cols x-side-first">
            <article class="entry-content x-prose">
                @if (count($sections) > 0)
                    {{ $html }}
                @else
                    <p>The Call for Abstracts is being prepared.</p>
                @endif
            </article>
            <aside class="x-stack" style="gap:1rem">
                <div class="x-card">
                    <h2 class="x-card-h">At a glance</h2>
                    <dl class="x-facts x-small" style="margin-bottom:1rem">
                        @foreach ($conference->keyDates() as $date)
                            <div style="grid-template-columns:8.5rem minmax(0,1fr)"><dt>{{ $date['label'] }}</dt><dd>{{ $date['date']->format('j F Y') }}</dd></div>
                        @endforeach
                        <div style="grid-template-columns:8.5rem minmax(0,1fr)"><dt>Conference</dt><dd>{{ $conference->datesText() }}</dd></div>
                    </dl>
                    @if ($conference->submissionWindow()->invites())
                        <a href="{{ route('conferences.submit', $conference) }}" class="btn btn-primary x-btn-sm">Submit an abstract</a>
                    @elseif ($conference->submissionWindow()->callIsOver())
                        <p class="x-small x-muted" style="margin:0">The call is closed.</p>
                    @endif
                </div>
            </aside>
        </div>
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
