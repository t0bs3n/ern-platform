@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Take out | People | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'people'])
    <div class="x-card">
        <h2 class="x-card-h">{{ $person->state === \App\Models\Researcher::HELD ? 'The same person: take out for good?' : 'Take this person out of the people view?' }}</h2>
        <p><strong>{{ $person->name }}</strong>{{ $person->institution ? ', '.$person->institution : '' }}. {{ \App\Atlas\PeopleDesk::number($works->count() + $others) }}.</p>
        <h3 class="x-h3">What happens</h3>
        <ul class="x-small">
            <li>The person disappears at once and for good from "Who studies it?", from the drawing of the co-authors and from the lists of people. Their own page is gone.</li>
            <li>The institution and the links to the works are deleted.</li>
            <li>If a member linked this page to their account, that link is removed.</li>
            <li>A later import does not bring them back.</li>
        </ul>
        <h3 class="x-h3">What stays</h3>
        <ul class="x-small">
            <li>The works stay in the database, with the name in the citation. The search still finds them by this name, as in a library catalog.</li>
            <li>The name and the ids stay in a closed list. Only the database team and the import read it. Without it, the next import would bring the person back.</li>
        </ul>
        <h3 class="x-h3">Before you go on</h3>
        <ul class="x-small">
            <li>This cannot be undone here.</li>
            @if ($notes > 0)
                <li>There {{ $notes === 1 ? 'is 1 open note' : 'are '.$notes.' open notes' }} with a text about this person. <a href="{{ route('admin.database.reports') }}">Read {{ $notes === 1 ? 'it' : 'them' }} first</a>.</li>
            @endif
            <li>Mark the person in the people file too, the same day.</li>
            <li>If works of somebody else stand under this name, <a class="x-u" href="{{ route('admin.database.people.show', $person->id) }}">separate them first</a>. Otherwise the other person disappears too.</li>
            @php $open = $similar->reject(\App\Atlas\PeopleDesk::objected(...)); @endphp
            @if ($open->isNotEmpty())
                <li>These people have a similar name. If one of them is the same person, take them out too:
                    @foreach ($open as $other)<a href="{{ route('admin.database.people.show', $other->id) }}">{{ $other->name }}</a>{{ $other->institution ? ' ('.$other->institution.')' : '' }}{{ $loop->last ? '.' : ', ' }}@endforeach</li>
            @endif
            <li>The comparison of names does not find names in other scripts, and not every other spelling. Search for those too.</li>
        </ul>
        <form method="POST" action="{{ route('admin.database.people.take-out', $person->id) }}">
            @csrf
            <input type="hidden" name="seen" value="{{ $seen }}">
            <div class="x-row">
                <button class="btn btn-primary" type="submit">Take out for good</button>
                <a class="btn btn-outline" href="{{ route('admin.database.people.show', $person->id) }}">Cancel</a>
            </div>
        </form>
    </div>
@endsection
