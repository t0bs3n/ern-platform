@extends('admin.layout', ['tab' => 'members', 'pageTitle' => 'Invite in writing | Admin area'])

@section('panel')
    <div style="min-width:0">
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">Invite in writing</h2>
            <a class="x-link" href="{{ route('admin.members.index') }}">Back to the member list</a>
        </div>
        <p class="x-small">These members get no invitation e-mail. Invite them by letter at least 14 days before the assembly.</p>
        @if ($members->isEmpty())
            <div class="x-empty">No member has asked for invitations by post.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable">
                    <thead><tr><th>Name</th><th>Member since</th><th>Kind</th><th>Since</th></tr></thead>
                    <tbody>
                        @foreach ($members as $member)
                            <tr>
                                <td><a class="x-link" href="{{ route('admin.members.show', $member) }}">{{ $member->full_name }}</a></td>
                                <td>{{ $member->approved_at->format('j F Y') }}</td>
                                <td>{{ $member->membership_kind?->short() ?? 'Not set' }}{{ $member->honorary ? ', honorary' : '' }}</td>
                                <td>{{ $member->invite_by_post_at ? 'since '.$member->invite_by_post_at->format('j F Y') : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
