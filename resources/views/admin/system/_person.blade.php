{{-- Who: an actor or a member in a log line (R1-39). No id: the platform itself. A left member shows no name. --}}
@if ($id === null)
    The platform
@elseif ($user === null || $user->membership_ended_at !== null)
    A member who has since left
@else
    <a class="x-link" href="{{ route('admin.members.show', $user->id) }}">{{ $user->first_name }} {{ $user->last_name }}</a>
@endif
