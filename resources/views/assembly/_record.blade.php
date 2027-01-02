{{-- The record of a General Assembly (R8-15), shared by the admin's result sheet ($sheet true) and the members' page of an ended assembly.
     Needs $assembly and $record (App\Assembly\AssemblyRecord::of()). Everything is printed with {{ }}. Never printed: who voted, a time of a vote,
     an e-mail address, the video link. The sheet adds the times of the attendance and the removed rows; the members' page does not. --}}
@php
    $sheet = $sheet ?? false;
    $zone = $assembly->localStart()->getTimezone();
    $at = fn ($time) => $time === null ? null : $time->setTimezone($zone)->format('H:i');
    $counts = $record['counts'];
    $empty = 'Not entered yet.';
@endphp
@if ($sheet)
    <div class="x-card x-stack" style="gap:.75rem">
        <h3 class="x-card-h" style="margin:0">{{ $assembly->title }}</h3>
        <dl class="x-facts x-small">
            <div><dt>Date</dt><dd>{{ $assembly->dateText() }}</dd></div>
            <div><dt>Time</dt><dd>{{ $assembly->timeText() }}</dd></div>
            @if ($assembly->opened_at !== null)
                <div><dt>Started</dt><dd>{{ $at($assembly->opened_at) }}</dd></div>
            @endif
            @if ($assembly->status === \App\Models\Assembly::ENDED && $assembly->ended_at !== null)
                <div><dt>Ended</dt><dd>{{ $at($assembly->ended_at) }}</dd></div>
            @endif
            <div><dt>Format</dt><dd>{{ $assembly->formatLabel() }}</dd></div>
            @if (\App\Assembly\AssemblyRecord::placeText($assembly) !== '')
                <div><dt>Place</dt><dd>{{ \App\Assembly\AssemblyRecord::placeText($assembly) }}</dd></div>
            @endif
        </dl>
    </div>
@endif

<div class="x-card x-stack" style="gap:.5rem">
    <p style="margin:0">Chair of the assembly: {{ filled($assembly->chair_name) ? $assembly->chair_name : $empty }}</p>
    <p style="margin:0">Minute taker: {{ filled($assembly->minute_taker_name) ? $assembly->minute_taker_name : $empty }}</p>
</div>

<div class="x-card x-stack" style="gap:.75rem">
    <p style="margin:0"><strong>{{ \App\Assembly\AssemblyRecord::countLine($counts) }}</strong></p>
    @if ($record['madeOrdinary'] !== null)
        <p class="x-small" style="margin:0">{{ $record['madeOrdinary'] }}</p>
    @endif
    @if ($record['counted']->isEmpty())
        <p class="x-small" style="margin:0">Nobody is on the attendance list.</p>
    @else
        <ul class="x-stack" style="gap:.25rem;margin:0;padding-left:1.25rem">
            @foreach ($record['counted'] as $row)
                <li>{{ $row->name }}@if ($sheet) <span class="x-small">({{ $at($row->checked_in_at) ?? 'time not recorded' }} to {{ $row->left_at === null ? 'the end' : $at($row->left_at) }}{{ $row->added_by !== null ? ', added by an admin' : '' }})</span>@endif</li>
            @endforeach
        </ul>
    @endif
    @if ($sheet && $record['removed']->isNotEmpty())
        <div class="x-stack" style="gap:.25rem">
            <p class="x-small" style="margin:0"><strong>Removed by an admin, not counted:</strong></p>
            <ul class="x-small" style="margin:0;padding-left:1.25rem">
                @foreach ($record['removed'] as $row)
                    <li>{{ $row->name }} ({{ $at($row->checked_in_at) ?? 'time not recorded' }} to {{ $at($row->left_at) ?? 'the end' }})</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>

@if ($sheet && $assembly->status === \App\Models\Assembly::OPEN)
    <div class="x-card x-stack" style="gap:.5rem" role="status">
        <p style="margin:0"><strong>The assembly is in session. This sheet is not final.</strong></p>
        @if ($record['unconfirmed'] > 0)
            <p style="margin:0">{{ $record['unconfirmed'] }} {{ $record['unconfirmed'] === 1 ? 'vote is' : 'votes are' }} not confirmed yet and {{ $record['unconfirmed'] === 1 ? 'is' : 'are' }} not on this sheet.</p>
        @endif
    </div>
@endif

<div class="x-stack" style="gap:1rem">
    <h3 class="x-h2" style="margin:0">Votes</h3>
    @forelse ($record['votes'] as $vote)
        @include('assembly._result', ['vote' => $vote, 'candidates' => $vote->candidates])
        @if ($vote->electsPeople())
            @php
                $elected = $vote->candidates->filter(fn ($c) => $c->isElected())->sortBy([['rank', 'asc'], ['position', 'asc'], ['id', 'asc']])->values();
            @endphp
            @if ($elected->isNotEmpty())
                <ul class="x-stack" style="gap:.25rem;margin:0;padding-left:1.25rem">
                    @foreach ($elected as $candidate)
                        <li>{{ $candidate->name }}: {{ $candidate->accepted_at !== null ? 'Accepted the election.' : 'Acceptance not recorded.' }}</li>
                    @endforeach
                </ul>
            @endif
        @endif
    @empty
        <p class="x-small" style="margin:0">No vote was confirmed.</p>
    @endforelse
</div>

<p style="margin:0">Votes were cast online and secretly (statutes § 15 (2)).</p>
@if ($sheet)
    <p class="x-small" style="margin:0">Made by the platform on {{ now($zone)->format('j F Y') }}. The signed minutes are the record.</p>
@endif
