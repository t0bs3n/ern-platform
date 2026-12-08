@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Duplicates | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'duplicates'])
    <div>
        <h2 class="x-h2">Possible duplicates</h2>
        <p class="x-small x-muted" style="margin:-.5rem 0 1rem">Published entries with the same title and year, or the same title and first author. At most {{ \App\Database\DuplicateFinder::MAX_PAIRS }} pairs are shown.</p>
        @if (count($pairs) === 0)
            <div class="x-empty">No possible duplicates found.</div>
        @else
            <ul class="x-list">
                @foreach ($pairs as $pair)
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">{{ $pair['reason'] }}</span>
                                @foreach ([$pair['a'], $pair['b']] as $entry)
                                    <span class="x-item-title" style="font-size:.9375rem">{{ $entry->title }}</span>
                                    <span class="x-item-by">{{ $entry->authors }} ({{ $entry->year }}) · {{ $entry->slug }}</span>
                                @endforeach
                            </div>
                            <div class="x-row">
                                <a class="btn btn-outline x-btn-sm" href="{{ route('admin.database.duplicates.compare', [$pair['a']->id, $pair['b']->id]) }}">Compare<span class="x-vh">: {{ $pair['a']->title }} and {{ $pair['b']->title }}</span></a>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection
