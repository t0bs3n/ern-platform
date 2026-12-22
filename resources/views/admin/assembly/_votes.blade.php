{{-- The votes of an assembly (R8-12). Per vote only the wording, the two tags and, once opened, "N of M have voted". Nothing about choices. --}}
@php($prepare = in_array($assembly->status, [\App\Models\Assembly::INVITED, \App\Models\Assembly::OPEN], true))
<section class="x-card x-stack" style="gap:.75rem" aria-labelledby="votes-h">
    <h3 class="x-card-h" id="votes-h" style="margin:0">Votes</h3>
    @if ($votes->isEmpty())
        <p class="x-small" style="margin:0">No vote prepared yet.</p>
    @else
        <ul class="x-stack" style="gap:.75rem;margin:0;padding:0;list-style:none">
            @foreach ($votes as $row)
                <li class="x-stack" style="gap:.25rem">
                    <a class="x-link" href="{{ route('admin.assembly.votes.edit', [$assembly, $row]) }}">{{ $row->title }}</a>
                    <span class="x-row" style="gap:.5rem">
                        <span class="x-tag x-grey">{{ $row->kindLabel() }}</span>
                        <span class="x-tag">{{ $row->statusLabel() }}</span>
                        @if (isset($progress[$row->id]))
                            <span class="x-small">{{ $progress[$row->id]['voted'] }} of {{ $progress[$row->id]['entitled'] }} have voted</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($prepare)
        <div class="x-row">
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.assembly.votes.create', [$assembly, 'kind' => 'question']) }}">Add a question</a>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.assembly.votes.create', [$assembly, 'kind' => 'election']) }}">Add an election</a>
        </div>
    @endif
    @if ($assembly->status === \App\Models\Assembly::ENDED && $votes->contains(fn ($row) => $row->electsPeople() && $row->status === \App\Models\AssemblyVote::CONFIRMED))
        @php($boardDone = $votes->filter(fn ($row) => $row->electsPeople() && $row->applied_at !== null)->map->applied_at->min())
        @can('administer')
            @if ($boardDone !== null)
                <p class="x-small" style="margin:0">The board list was updated from this assembly on {{ $boardDone->setTimezone($assembly->timezone ?: \App\Models\Assembly::DEFAULT_TIMEZONE)->format('j F Y') }}.</p>
            @elseif (\App\Assembly\BoardUpdate::mayFollowFrom($votes))
                <p class="x-small" style="margin:0"><a class="x-link" href="{{ route('admin.assembly.board', $assembly) }}">Update the board list</a></p>
            @endif
        @endcan
    @endif
</section>
