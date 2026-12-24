@extends('layouts.site', ['nav' => 'atlas', 'title' => 'What is missing in esports research?', 'description' => 'Which topics of esports research hardly anyone has studied with which method, in which country or together with which other topic.'])

@php
    use App\Atlas\GapTable;
    use App\Atlas\Topics;
    $gaps = $table->gaps();
    $marked = [];
    foreach ($gaps as $gap) {
        $marked[$gap['topic']][$gap['column']] = true;
        if ($table->by === 'topic') {
            $marked[$gap['column']][$gap['topic']] = true;
        }
    }
    $count = fn (int $works) => number_format($works).' '.($works === 1 ? 'work' : 'works');
@endphp

@push('head')
    <link rel="canonical" href="{{ $table->by === 'method' ? route('atlas.gaps') : route('atlas.gaps', ['by' => $table->by]) }}">
@endpush

@section('content')
    <div class="container-ern content-wrap x-stack x-atlas-part">
        <div>
            <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('atlas') }}">Atlas</a></li><li aria-current="page">What is missing?</li></ol></nav>
            <h1>What is missing?</h1>
            <p class="x-lead x-muted">Combinations few have studied. A gap has less than half of the works that an even mix would give, when that would be at least 8. Not every gap is worth filling. Some combinations simply make little sense.</p>
            <p><a class="btn btn-outline x-btn-sm" href="{{ route('atlas') }}#gaps">Show the gaps in the drawing</a></p>
        </div>
        <nav aria-label="Tables" class="x-chips">
            @foreach (GapTable::BY as $by => $name)
                <a class="x-chip" href="{{ $by === 'method' ? route('atlas.gaps') : route('atlas.gaps', ['by' => $by]) }}"@if ($by === $table->by) aria-current="page"@endif>{{ $name }}</a>
            @endforeach
        </nav>
        <section>
            <h2 class="x-atlas-h">The widest gaps</h2>
            @if ($gaps === [])
                <p>No combination counts as a gap here. There are too few works to say so.</p>
            @else
                <ol class="x-atlas-gaplist">
                    @foreach (array_slice($gaps, 0, 24) as $gap)
                        <li><a href="{{ route('atlas.topic', $gap['topic']) }}">{{ Topics::short($gap['topic']) }}</a>, studied {{ $table->how($gap['column']) }}: {{ $count($gap['works']) }}. An even mix would give about {{ number_format($gap['even']) }}.</li>
                    @endforeach
                </ol>
            @endif
        </section>
        <section>
            <h2 class="x-atlas-h">{{ GapTable::BY[$table->by] }}</h2>
            <div class="x-atlas-sheet" tabindex="0" role="region" aria-label="{{ GapTable::BY[$table->by] }}, table">
                <table>
                    <caption class="x-small x-muted">Numbers are works. Gaps stand in purple, with the sign ▽.</caption>
                    <thead><tr><th scope="col">Topic</th>@foreach ($table->columns as $name)<th scope="col">{{ $name }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($table->cells as $topic => $row)
                            <tr>
                                <th scope="row"><a href="{{ route('atlas.topic', $topic) }}">{{ Topics::short($topic) }}</a></th>
                                @foreach ($row as $column => $works)
                                    @if ($table->by === 'topic' && $topic === $column)
                                        <td><span class="x-vh">the same topic</span></td>
                                    @elseif (isset($marked[$topic][$column]))
                                        <td class="x-gap">{{ number_format($works) }}<span class="x-vh">, a gap</span></td>
                                    @else
                                        <td>{{ number_format($works) }}</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        @include('atlas._plain')
    </div>
@endsection
