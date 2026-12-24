{{-- Links to people with a similar name (R9-13). --}}
@if ($similar->isEmpty())
    <p class="x-small">Nobody.</p>
@else
    <ul class="x-small">
        @foreach ($similar as $other)
            <li><a href="{{ route('admin.database.people.show', $other->id) }}">{{ $other->name }}</a>{{ $other->institution ? ', '.$other->institution : '' }}{{ \App\Atlas\PeopleDesk::objected($other) ? ' (does not want to be listed)' : '' }}</li>
        @endforeach
    </ul>
@endif
