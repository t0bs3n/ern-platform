@php
    $editing = $person->exists;
    $linked = $editing && $person->isLinked();
    $q = $q ?? '';
    $hits = $hits ?? null;
@endphp
@extends('admin.layout', ['tab' => 'content', 'pageTitle' => ($editing ? 'Edit person' : 'New person').' | Admin area'])

@section('panel')
    <div class="x-stack" style="max-width:40rem">
        <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate
              action="{{ $editing ? route('admin.content.people.update', $person) : route('admin.content.people.store') }}">
            @csrf
            @if ($editing)
                @method('PUT')
                <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($person, \App\Http\Controllers\Admin\TeamMemberController::FORM_COLUMNS) }}">
            @endif
            <div class="x-row x-between">
                <h2 class="x-card-h" style="margin:0">{{ $editing ? 'Edit person' : 'New person' }}</h2>
                <a class="x-link" href="{{ route('admin.tab', 'content') }}">Back to the content</a>
            </div>
            <p class="x-small x-muted" style="margin:0">Shown on About Us. Only people who hold the role: never candidates of an election.</p>

            <fieldset class="x-fieldset" id="f-group" @error('group') aria-describedby="f-group-err" @enderror>
                <legend>Shown under</legend>
                @foreach (\App\Models\TeamMember::GROUPS as $value => $label)
                    <label class="x-check" for="f-group-{{ $value }}"><input type="radio" id="f-group-{{ $value }}" name="group" value="{{ $value }}" @checked(old('group', $person->group) === $value)><span>{{ $label }}</span></label>
                @endforeach
                <x-field-error name="group" id="f-group" />
            </fieldset>
            @if ($linked)
                <dl class="x-facts x-small">
                    <div><dt>Name</dt><dd>{{ $person->shownName() }}</dd></div>
                    <div><dt>Institution or organization</dt><dd>{{ $person->shownAffiliation() ?? 'Not given' }}</dd></div>
                </dl>
                <p class="x-small x-muted" style="margin:0">Name and institution come from the member's profile.</p>
            @else
                <x-field name="name" label="Name" :value="old('name', $person->name)" mark="required" />
                <x-field name="affiliation" label="Institution or organization" :value="old('affiliation', $person->affiliation)" help="For example: University of Agder, NO" />
            @endif
            <x-field name="role_title" label="Role" :value="old('role_title', $person->role_title)" help="For example: Chair, Board Member, Ombudsperson" mark="required" />
            <x-field name="position" label="Order" type="number" :value="old('position', $person->position)" help="Smaller numbers come first. Leave empty to add at the end." min="0" />
            <x-field name="term_from" label="Term from" type="date" :value="old('term_from', $person->term_from?->toDateString())" />
            <x-field name="term_until" label="Term until" type="date" :value="old('term_until', $person->term_until?->toDateString())" help="Leave empty while the term runs." />

            <div class="x-row"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>

        <div class="x-card x-stack" style="gap:.75rem" id="linked-account">
            <h2 class="x-card-h" style="margin:0">Linked member account</h2>
            @error('user_id')<span class="x-err" role="alert">{{ $message }}</span>@enderror
            @if (! $editing)
                <p class="x-small x-muted" style="margin:0">Save the person first, then link a member account.</p>
            @elseif ($linked)
                <p style="margin:0"><strong>{{ $person->shownName() }}</strong> (linked)</p>
                <form method="POST" action="{{ route('admin.content.people.unlink', $person) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline" type="submit">Unlink</button>
                </form>
            @else
                <p class="x-small x-muted" style="margin:0">No account: type the name.</p>
                <form class="x-row" method="GET" action="{{ route('admin.content.people.edit', $person) }}" role="search" style="gap:.5rem;align-items:flex-end">
                    <label class="x-field" for="f-member-search" style="flex:1">
                        <span>Search for a member</span>
                        <input class="x-input" id="f-member-search" name="q" type="search" maxlength="100" value="{{ $q }}" autocomplete="off">
                    </label>
                    <button class="btn btn-outline" type="submit">Search</button>
                </form>
                @if ($hits !== null)
                    <ul class="x-admlist">
                        @forelse ($hits as $hit)
                            <li>
                                <span>{{ $hit->full_name }}</span>
                                <form method="POST" action="{{ route('admin.content.people.link', $person) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="user_id" value="{{ $hit->id }}">
                                    <button class="btn btn-outline x-btn-sm" type="submit">Link<span class="x-vh"> {{ $hit->full_name }}</span></button>
                                </form>
                            </li>
                        @empty
                            <li><span class="x-muted">No member found.</span></li>
                        @endforelse
                    </ul>
                @endif
            @endif
        </div>

        @if ($editing)
            <form class="x-card" method="POST" action="{{ route('admin.content.people.destroy', $person) }}">
                @csrf
                @method('DELETE')
                <h2 class="x-card-h">Remove from About Us</h2>
                <p class="x-small x-muted">{{ $person->shownName() }} is no longer shown. This cannot be undone, but the person can be added again.</p>
                <button class="btn btn-outline x-btn-wrap" type="submit">Remove {{ $person->shownName() }}</button>
            </form>
        @endif
    </div>
@endsection
