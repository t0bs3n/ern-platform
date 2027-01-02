{{-- The result of one closed or confirmed vote (R8-14), shared by the admin pages and the member page. Needs $vote (hasResult()), $candidates (its candidates). Everything is printed with {{ }}. --}}
@php
    $election = $vote->isElection();
    $unopposed = $vote->isUnopposed();
    $person = $unopposed ? $candidates->first() : null;
    $confirmed = $vote->status === \App\Models\AssemblyVote::CONFIRMED;
    $rows = $election ? $candidates->sortBy([['votes', 'desc'], ['position', 'asc'], ['id', 'asc']])->values() : collect();
    $hasTie = $rows->contains(fn ($c) => $c->outcome === \App\Models\AssemblyCandidate::TIE);
    $shared = $rows->filter(fn ($c) => $c->isElected())->groupBy('rank')->filter(fn ($group) => $group->count() > 1);
@endphp
<div class="x-card x-stack" style="gap:.75rem" data-result="{{ $vote->id }}">
    <h3 class="x-card-h" style="margin:0">{{ $vote->title }}</h3>
    @if ($election)
        <div class="x-table">
            <table class="x-plaintable">
                <thead><tr><th>Candidate</th><th>Votes</th><th>Rank</th><th>Result</th></tr></thead>
                <tbody>
                    @foreach ($rows as $candidate)
                        <tr>
                            <td>{{ $candidate->name }}</td>
                            <td>{{ (int) $candidate->votes }}</td>
                            <td>{{ $candidate->rank ?? '' }}</td>
                            <td>{{ $candidate->outcomeLabel() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p style="margin:0">Empty ballots: {{ (int) $vote->empty_count }}. Ballots cast: {{ (int) $vote->ballots_count }}. Ordinary members present and entitled: {{ (int) $vote->present_count }}.</p>
        @if ($hasTie)
            <p style="margin:0">Tie: nobody is elected for the tied places. Hold a new election between the tied candidates.</p>
        @endif
        @foreach ($shared as $group)
            <p style="margin:0">Equal votes decide no order between {{ $group->pluck('name')->implode(', ') }}.</p>
        @endforeach
    @else
        @if ($person !== null)
            <p style="margin:0">Do you elect {{ $person->name }} as {{ $vote->title }}?</p>
        @endif
        <p style="margin:0">Yes: {{ (int) $vote->yes_count }}, No: {{ (int) $vote->no_count }}, Abstain: {{ (int) $vote->abstain_count }}. Votes cast: {{ (int) $vote->yes_count + (int) $vote->no_count }}. Ordinary members present and entitled: {{ (int) $vote->present_count }}. <strong>@if ($person !== null){{ $person->name }} is {{ $vote->passed ? 'elected.' : 'not elected.' }}@else{{ $vote->passed ? 'Passed.' : 'Not passed.' }}@endif</strong></p>
        @if ((int) $vote->abstain_count > 0)
            <p class="x-small" style="margin:0">Abstentions do not count as votes cast.</p>
        @endif
        @if ($vote->topic === \App\Assembly\VoteTopic::Discharge->value)
            <p class="x-small" style="margin:0">Board members did not vote on the discharge of the board.</p>
        @endif
        @if ($vote->topic === \App\Assembly\VoteTopic::Dissolution->value && $vote->members_count !== null)
            <p class="x-small" style="margin:0" data-dissolution-count>Members present: {{ (int) $vote->present_all_count }} (ordinary: {{ (int) $vote->present_ordinary_count }}). Members of ERN: {{ (int) $vote->members_count }} (ordinary: {{ (int) $vote->ordinary_members_count }}). Three quarters of the ordinary members: {{ intdiv(3 * (int) $vote->ordinary_members_count + 3, 4) }}. The chair checks the attendance (statutes § 14) and records it in the minutes.</p>
        @endif
        @if ($vote->majority === \App\Assembly\VoteTopic::THREE_QUARTERS)
            <p class="x-small" style="margin:0">Needs three quarters of the votes cast.</p>
        @endif
    @endif
    @if ($confirmed)
        <p class="x-small" style="margin:0">Recorded who has voted, then deleted it when the result was confirmed. The ballots were never linked to anyone.</p>
    @else
        <p class="x-small" style="margin:0"><strong>Not confirmed yet.</strong></p>
    @endif
</div>
