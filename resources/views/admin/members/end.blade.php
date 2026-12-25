@extends('admin.layout', ['tab' => 'members', 'pageTitle' => 'End membership | Admin area'])

@section('panel')
    <div class="x-card">
        <h2 class="x-card-h">End membership</h2>
        <dl class="x-facts x-small">
            <div><dt>Member</dt><dd>{{ $member->full_name }}</dd></div>
            <div><dt>Member since</dt><dd>{{ $member->approved_at->format('j F Y') }}</dd></div>
            @if ($member->membership_end_requested_at)
                <div><dt>End of membership</dt><dd>Left on {{ $member->membership_end_requested_at->copy()->setTimezone(config('ern.event_timezone'))->format('j F Y') }}</dd></div>
            @endif
        </dl>
        @if ($member->hasRole(\App\Enums\Role::Admin, \App\Enums\Role::FinalEditor))
            <p class="x-small">Give the role to someone else first.</p>
            <a class="x-link" href="{{ route('admin.members.show', $member) }}">Cancel</a>
        @else
            <form method="POST" action="{{ route('admin.members.end.store', $member) }}">
                @csrf
                <p class="x-small">End this membership? The name and contact details are removed and the account can no longer sign in. The name stays in the records of General Assemblies, submissions and lectures. This cannot be undone.</p>
                <div class="x-row">
                    <button class="btn btn-primary" type="submit">End membership</button>
                    <a class="x-link" href="{{ route('admin.members.show', $member) }}">Cancel</a>
                </div>
            </form>
        @endif
    </div>
@endsection
