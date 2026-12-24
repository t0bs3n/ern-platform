{{-- The way from one plain page to the others. --}}
@php use App\Atlas\Topics; @endphp
<nav aria-label="Pages of the atlas" class="x-atlas-pages">
    <h2 class="x-atlas-h">More of the atlas</h2>
    <p><a href="{{ route('atlas.people') }}">Who studies it?</a> People and their co-authors.</p>
    <p><a href="{{ route('atlas.gaps') }}">What is missing?</a> Combinations few have studied.</p>
    <ul>
        @foreach (Topics::keys() as $one)
            <li><a href="{{ route('atlas.topic', $one) }}">{{ Topics::short($one) }}</a></li>
        @endforeach
    </ul>
</nav>
