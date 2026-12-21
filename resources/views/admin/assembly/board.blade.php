@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Update the board list | Admin area'])

@section('panel')
    @php
        $refusal = $refusal ?? ($errors->first('board') ?: null);
        $choices = \App\Assembly\BoardUpdate::CHOICES;
        $dateText = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('j F Y');
    @endphp
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <div class="x-row x-between">
            <div>
                <span class="x-item-meta">{{ $assembly->title }}, {{ $assembly->statusLabel() }}</span>
                <h2 class="x-card-h" style="margin:.125rem 0 0">Update the board list</h2>
            </div>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        </div>

        @if ($refusal !== null && ! ($notEnded && $refusal === \App\Assembly\BoardUpdate::NOT_ENDED))
            <div class="x-card" role="alert"><p class="x-small" style="margin:0">{{ $refusal }}</p></div>
        @endif

        @if ($notEnded)
            <div class="x-card"><p style="margin:0">{{ \App\Assembly\BoardUpdate::NOT_ENDED }}</p></div>
        @elseif ($elections->isEmpty())
            <div class="x-card"><p style="margin:0">{{ \App\Assembly\BoardUpdate::NO_ELECTION }}</p></div>
        @else
            <form class="x-card x-stack" style="gap:1rem" method="GET" action="{{ route('admin.assembly.board', $assembly) }}">
                <p style="margin:0">Choose the elections that form the board: the election of the whole board, then the elections of the 1st and the 2nd Chair from those elected. The others become deputies in the order of their votes in the first election.</p>
                @foreach ($elections as $election)
                    <label class="x-field" for="use-{{ $election->id }}">
                        <span>{{ $election->title }} (Places to fill: {{ (int) $election->places }})</span>
                        <select class="x-input" id="use-{{ $election->id }}" name="use[{{ $election->id }}]">
                            @foreach ($choices as $value => $label)
                                <option value="{{ $value }}" @selected(($use[$election->id] ?? 'none') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
                <small class="x-muted">A by-election or a new election after a tie is not handled here. Enter these by hand under Content.</small>
                <div class="x-row"><button class="btn btn-outline" type="submit">Show the preview</button></div>
            </form>
        @endif

        @if ($plan !== null)
            <section class="x-card x-stack" style="gap:1rem" aria-labelledby="board-preview-h">
                <h3 class="x-card-h" id="board-preview-h" style="margin:0">Preview</h3>
                <div class="x-stack" style="gap:.5rem">
                    <p style="margin:0"><strong>These become the board, in this order:</strong></p>
                    <ol style="margin:0;padding-left:1.5rem">
                        @foreach ($plan->board as $line)
                            <li>{{ $line['name'] }} ({{ $line['role'] }}) <span class="x-tag {{ $line['entry'] === null ? '' : 'x-grey' }}">{{ $line['entry'] === null ? 'New' : 'Re-elected' }}</span></li>
                        @endforeach
                    </ol>
                </div>
                <div class="x-stack" style="gap:.5rem">
                    <p style="margin:0"><strong>These move to Former board members:</strong></p>
                    @if ($plan->former === [])
                        <p style="margin:0">Nobody.</p>
                    @else
                        <ul style="margin:0;padding-left:1.5rem">
                            @foreach ($plan->former as $line)
                                <li>{{ $line['name'] }} (term ends {{ $dateText($line['until']) }})
                                    @if ($line['hint'])
                                        <br><small class="x-muted">Same name as a new board member. If it is the same person, link the entry under Content first.</small>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <p style="margin:0">New board members start on {{ $dateText($plan->startDate) }}.</p>
                <p style="margin:0">Volunteers do not change. Admin rights do not change.</p>
                <form class="x-row" method="POST" action="{{ route('admin.assembly.board.apply', $assembly) }}">
                    @csrf
                    @foreach ($use as $id => $value)
                        <input type="hidden" name="use[{{ $id }}]" value="{{ $value }}">
                    @endforeach
                    <input type="hidden" name="fingerprint" value="{{ $plan->fingerprint() }}">
                    <button class="btn btn-primary" type="submit">Update the board list</button>
                </form>
            </section>
        @endif
    </div>
@endsection
