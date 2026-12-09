@php
    $members = fn (int $n) => $n.' '.($n === 1 ? 'member' : 'members');
@endphp
@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Send the invitation | Admin area'])

@section('panel')
    <div class="x-card x-stack" style="gap:1rem;max-width:56rem">
        <h2 class="x-card-h" style="margin:0">Send the invitation</h2>
        <dl class="x-facts x-small">
            <div><dt>Title</dt><dd>{{ $assembly->title }}</dd></div>
            <div><dt>Date</dt><dd>{{ $assembly->whenText() }}</dd></div>
        </dl>
        @if (! $enabled)
            <p class="x-small" role="alert" style="margin:0">{{ \App\Http\Controllers\Admin\MemberMailingSendController::OFF_MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        @elseif ($tooClose)
            <p class="x-small" role="alert" style="margin:0">{{ \App\Http\Controllers\Admin\AssemblyInvitationController::TOO_CLOSE_MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        @elseif ($emailCount + $postCount === 0)
            <p class="x-small" role="alert" style="margin:0">{{ \App\Http\Controllers\Admin\MemberMailingSendController::NO_MEMBERS_MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        @else
            <form class="x-stack" style="gap:.75rem" method="POST" action="{{ route('admin.assembly.invite.store', $assembly) }}">
                @csrf
                <p class="x-small" style="margin:0">Send the invitation to {{ $members($emailCount) }} by e-mail now? It goes out in small batches over the next minutes and cannot be called back.</p>
                @if ($postCount > 0)
                    <p class="x-small" style="margin:0">{{ $members($postCount) }} asked for invitations by post. Invite them by letter on the same day: see <a class="x-link" href="{{ route('admin.members.by-post') }}">Invite in writing</a>.</p>
                @endif
                <p class="x-small" style="margin:0">After this, date, time, format, place, video link and agenda can no longer be changed.</p>
                @if ($otherGoingOut)
                    <p class="x-small" style="margin:0">Another e-mail to all members is going out. The invitation goes first.</p>
                @endif
                <div class="x-row">
                    <button class="btn btn-primary" type="submit">Send the invitation</button>
                    <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
                </div>
            </form>
        @endif
    </div>
@endsection
