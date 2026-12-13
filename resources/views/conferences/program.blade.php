@extends('layouts.site', ['nav' => 'conferences', 'title' => $title, 'description' => 'The program of '.$conference->name.': by day and session, with every talk linked to its abstract.'])

@section('content')
    @if ($conference->status === \App\Models\Conference::UPCOMING)
        @include('conferences._upcoming-head', ['active' => 'program'])
    @else
        @include('conferences._past-head', ['active' => 'program'])
    @endif
    <div class="container-ern content-wrap x-stack" role="tabpanel">
        <h2 class="x-vh">Program of {{ $conference->name }}</h2>
        @if (! $published)
            {{-- Before "Publish the program" (R4-12): the frame text and the team's note, and a look at a past program beside them. --}}
            <div class="x-cols">
                <div class="x-stack">
                    <p class="x-muted x-lead" style="margin:0">The program is published here after the review.</p>
                    @if (filled($conference->program_note))
                        <div class="entry-content x-prose">{{ $conference->programNoteHtml() }}</div>
                    @endif
                </div>
                <aside class="x-card x-stack" style="gap:.75rem;align-items:flex-start">
                    <h3 class="x-card-h" style="margin:0">How the program will look</h3>
                    <p style="margin:0">By day and session, with every talk linked to its abstract, and a personal agenda.</p>
                    @if ($example)
                        <a class="btn btn-outline x-btn-sm" href="{{ route('conferences.show', [$example, 'program']) }}">See the {{ $example->name }} program</a>
                    @endif
                </aside>
            </div>
        @else
            <p class="x-small x-muted" style="margin:0">All times are {{ $conference->time_label }}.</p>
            @php $onMine = $agenda !== null && $agenda['mine']; $mineQuery = $onMine ? '&mine=1' : ''; @endphp
            @if ($days !== [])
                {{-- The day chips are plain links: each is a GET address (?day=YYYY-MM-DD). A member also gets "My agenda" (R4-14). --}}
                <div class="x-chips" role="group" aria-label="Day">
                    @foreach ($days as $date => $count)
                        <a class="x-chip" href="{{ route('conferences.show', [$conference, 'program']) }}?day={{ $date }}{{ $mineQuery }}" @if ($date === $day) aria-current="page" @endif>{{ \Illuminate\Support\Carbon::parse($date)->format('l j F') }}</a>
                    @endforeach
                    @if ($agenda !== null)
                        <span class="x-chip-sep" aria-hidden="true"></span>
                        <a class="x-chip" href="{{ route('conferences.show', [$conference, 'program']) }}?day={{ $day }}{{ $onMine ? '' : '&mine=1' }}" @if ($onMine) aria-current="true" @endif>My agenda (<span data-agenda-count>{{ $agenda['count'] }}</span>)</a>
                    @endif
                </div>
            @endif
            @if ($agenda !== null)
                <p class="x-small x-muted" style="margin:0" data-agenda-line @if ($agenda['count'] === 0) hidden @endif>Your agenda holds the talks you plan to attend. It is separate from your saved library.</p>
                <p class="x-small" role="status" style="margin:0" data-agenda-status></p>
                <template data-agenda-icon><x-icon name="clock" /></template>
                <div class="x-stack" style="gap:.75rem" data-agenda-clashes aria-live="polite">
                    @foreach ($agenda['clashes'] as [$first, $second])
                        <div class="x-card x-notice">
                            <x-icon name="clock" />
                            <div>
                                <strong>Two talks in your agenda overlap</strong>
                                <p class="x-small" style="margin:.25rem 0 0">{{ $first->label() }} ({{ \App\Conference\ProgramPage::time($first->starts_at, $conference) }}{{ $first->room ? ', '.$first->room->name : '' }}) and {{ $second->label() }} ({{ \App\Conference\ProgramPage::time($second->starts_at, $conference) }}{{ $second->room ? ', '.$second->room->name : '' }}).</p>
                            </div>
                        </div>
                    @endforeach
                    @if ($agenda['moreClashes'] > 0)
                        <p class="x-small" style="margin:0">{{ $agenda['moreClashes'] }} more {{ $agenda['moreClashes'] === 1 ? 'pair' : 'pairs' }} of talks in your agenda overlap on this day.</p>
                    @endif
                </div>
            @endif
            @forelse ($cards as $card)
                @php
                    $session = $card['session'];
                    $stream = \App\Conference\ProgramPage::streamUrl($session);
                @endphp
                <section class="x-card x-session" aria-labelledby="session-{{ $session->id }}">
                    <div class="x-row x-between" style="margin-bottom:1rem">
                        <h3 id="session-{{ $session->id }}" style="margin:0">{{ $session->title }}</h3>
                        <span class="x-small x-muted">{{ \App\Conference\ProgramPage::time($session->starts_at, $conference) }} to {{ \App\Conference\ProgramPage::time($session->ends_at, $conference) }}</span>
                    </div>
                    @if (filled($session->note))
                        <p class="x-small x-muted" style="margin:-.5rem 0 1rem">{{ $session->note }}</p>
                    @endif
                    @if ($stream)
                        <p class="x-small" style="margin:-.5rem 0 1rem"><a class="x-link" href="{{ $stream }}" target="_blank" rel="noopener noreferrer">Watch online<span class="x-vh"> ({{ $session->title }}, opens in a new tab)</span></a></p>
                    @endif
                    @if ($card['plenary']->isNotEmpty())
                        <ul class="x-slots" style="margin-bottom:1rem">
                            @foreach ($card['plenary'] as $slot)
                                @include('conferences._slot', ['slot' => $slot, 'agenda' => $agenda, 'inBreak' => $session->kind === 'break'])
                            @endforeach
                        </ul>
                    @endif
                    @if ($card['rooms'] !== [])
                        <div class="x-halls">
                            @foreach ($card['rooms'] as $room)
                                <div>
                                    <h4 class="x-h4" style="margin-top:0">{{ $room['name'] }}</h4>
                                    <ul class="x-slots">
                                        @foreach ($room['slots'] as $slot)
                                            @include('conferences._slot', ['slot' => $slot, 'agenda' => $agenda, 'inBreak' => $session->kind === 'break'])
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @empty
                <div class="x-empty">{{ $onMine ? 'Nothing from this day is in your agenda yet. Use the plus next to a talk.' : 'No sessions on this day.' }}</div>
            @endforelse
        @endif
        @include('conferences._sponsor-band', ['foot' => true])
    </div>
@endsection
