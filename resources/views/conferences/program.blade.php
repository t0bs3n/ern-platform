@extends('layouts.site', ['nav' => 'conferences', 'title' => $title, 'description' => 'The program of '.$conference->name.': by day and session, with every talk linked to its abstract.'])

@section('content')
    @if ($conference->status === \App\Models\Conference::UPCOMING)
        @include('conferences._upcoming-head', ['active' => 'program'])
    @else
        @include('conferences._past-head', ['active' => 'program'])
    @endif
    <div class="container-ern content-wrap x-stack" role="tabpanel" data-conference-zone="{{ $conference->timezone }}">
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
            <p class="x-small x-muted" style="margin:0" data-own-time-note>All times are {{ $conference->time_label }}.</p>
            @php
                $guestAgenda ??= null;
                $onMine = $agenda !== null && $agenda['mine'];
                $guestMine = $guestAgenda !== null && $guestAgenda['mine'];
                $mineQuery = ($onMine || $guestMine) ? '&mine=1' : '';
                $programUrl = route('conferences.show', [$conference, 'program']);
            @endphp
            @if ($days !== [])
                {{-- The day chips are plain links: each is a GET address (?day=YYYY-MM-DD). A member also gets "My agenda" (R4-14). --}}
                <div class="x-chips x-daychips" role="group" aria-label="Day">
                    @foreach ($days as $date => $count)
                        <a class="x-chip" href="{{ route('conferences.show', [$conference, 'program']) }}?day={{ $date }}{{ $mineQuery }}" @if ($date === $day) aria-current="page" @endif>{{ \Illuminate\Support\Carbon::parse($date)->format('l j F') }}</a>
                    @endforeach
                    @if ($agenda !== null)
                        <span class="x-chip-sep" aria-hidden="true"></span>
                        <a class="x-chip" href="{{ route('conferences.show', [$conference, 'program']) }}?day={{ $day }}{{ $onMine ? '' : '&mine=1' }}" @if ($onMine) aria-current="true" @endif><span>My agenda (<span data-agenda-count>{{ $agenda['count'] }}</span>)</span></a>
                    @endif
                    @if ($guestAgenda !== null)
                        <span class="x-chip-sep" aria-hidden="true" hidden data-agenda-guest-chip></span>
                        <a class="x-chip" hidden data-agenda-guest-chip href="{{ $programUrl }}?day={{ $day }}{{ $guestMine ? '' : '&mine=1' }}" @if ($guestMine) aria-current="true" @endif><span>My agenda (<span data-agenda-guest-count>0</span>)</span></a>
                    @endif
                </div>
            @endif
            @if ($guestAgenda !== null)
                {{-- The agenda of a guest (R4-15): kept in this browser by the script. Everything here stays hidden until the script has storage. --}}
                <div hidden data-agenda-guest-root data-conference="{{ $conference->slug }}" data-slots="{{ implode(' ', $guestAgenda['slots']) }}" data-mine="{{ $guestMine ? '1' : '0' }}"
                     data-text-added="Added to your agenda. It is kept in this browser. Sign in to keep it in your account."
                     data-text-removed="Removed from your agenda."
                     data-text-full="Your agenda for {{ $conference->name }} is full at {{ \App\Conference\MemberAgenda::LIMIT }} talks. Remove one to add another."
                     data-text-blocked="This browser does not let the site keep your agenda. Sign in to add talks."
                     data-text-clash="Two talks in your agenda overlap"
                     data-text-more-one="1 more pair of talks in your agenda overlap on this day."
                     data-text-more="{n} more pairs of talks in your agenda overlap on this day."></div>
                {{-- "Add my agenda to my calendar" (R4-16): a form a visitor's own press sends; the script puts the ids of this browser into it. No ids in the markup. --}}
                <div class="x-row x-between x-small x-noprint" hidden data-agenda-guest-line>
                    <span class="x-muted">Your agenda holds the talks you plan to attend. It is separate from your saved library. It is kept in this browser. <a class="x-link" href="{{ route('login') }}">Sign in</a> to keep it in your account. The file does not change when the program changes. Download it again after a change.</span>
                    <form method="POST" action="{{ route('conferences.agenda.ics.guest', $conference->slug) }}" data-agenda-ics data-conference="{{ $conference->slug }}" data-text-calendar-empty="{{ \App\Http\Controllers\ConferenceAgendaCalendarController::NOTHING }}">
                        @csrf
                        <input type="hidden" name="day" value="{{ $day }}">
                        @if ($guestMine)<input type="hidden" name="mine" value="1">@endif
                        <button type="submit" class="btn btn-outline x-btn-sm">Add my agenda to my calendar</button>
                    </form>
                </div>
                <p class="x-small" role="status" style="margin:0" data-agenda-status>{{ session('agenda_calendar_status') }}</p>
                <template data-agenda-icon><x-icon name="clock" /></template>
                <div class="x-stack" style="gap:.75rem" data-agenda-clashes aria-live="polite"></div>
                <div class="x-empty" hidden data-agenda-guest-empty>Nothing from this day is in your agenda yet. Use the plus next to a talk.</div>
            @endif
            @if ($agenda !== null)
                @include('conferences._agenda-move', ['conference' => $conference])
                {{-- "Add my agenda to my calendar" (R4-16): a plain link to the member's own file; the script only hides the row at 0 talks. --}}
                <div class="x-row x-between x-small x-noprint" data-agenda-line @if ($agenda['count'] === 0) hidden @endif>
                    <span class="x-muted">Your agenda holds the talks you plan to attend. It is separate from your saved library. The file does not change when the program changes. Download it again after a change.</span>
                    <a class="btn btn-outline x-btn-sm" href="{{ route('conferences.agenda.ics', $conference->slug) }}{{ $day !== '' ? '?day='.$day : '' }}">Add my agenda to my calendar</a>
                </div>
                <p class="x-small" role="status" style="margin:0" data-agenda-status>{{ session('agenda_move_status') ?? session('agenda_calendar_status') }}</p>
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
                                @include('conferences._slot', ['slot' => $slot, 'agenda' => $agenda, 'guestAgenda' => $guestAgenda, 'inBreak' => $session->kind === 'break'])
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
                                            @include('conferences._slot', ['slot' => $slot, 'agenda' => $agenda, 'guestAgenda' => $guestAgenda, 'inBreak' => $session->kind === 'break'])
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
