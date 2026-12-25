@extends('admin.layout', ['tab' => 'members', 'pageTitle' => 'Invite in writing | Admin area'])

@section('panel')
    <div style="min-width:0">
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">Invite in writing</h2>
            <a class="x-link" href="{{ route('admin.members.index') }}">Back to the member list</a>
        </div>
        <p class="x-small">These members get no invitation e-mail. Invite them by letter. 14 whole days must lie between the day you post the letters and the assembly.</p>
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

        @foreach ($assemblies as $row)
            @php
                $mailing = $row['mailing'];
                $parts = [
                    ['Invite by letter', $row['byPost']],
                    ['The e-mail could not be sent, or the mail server did not confirm it', $row['unusable']],
                ];
                if ($row['missed']->isNotEmpty()) {
                    $parts[] = ['Not invited yet, because they had asked to end their membership and then stayed', $row['missed']];
                }
                if ($mailing->finished_at !== null) {
                    $parts[] = ['Joined after the invitation went out', $row['joined']];
                }
            @endphp
            <section class="x-card x-stack" style="gap:.75rem;margin-top:1.5rem" aria-labelledby="assembly-{{ $row['assembly']->id }}-h">
                <h3 class="x-card-h" id="assembly-{{ $row['assembly']->id }}-h" style="margin:0">{{ $row['assembly']->title }}, {{ $row['assembly']->localStart()->format('j F Y') }}</h3>
                <p class="x-small" style="margin:0">Post the letters by {{ $row['assembly']->lastInvitationDay()->format('j F Y') }} at the latest.</p>
                @if ($mailing->isActive())
                    <p class="x-small" style="margin:0">The invitation is still going out. This list grows until it is finished.</p>
                @endif
                @foreach ($parts as [$label, $people])
                    <div>
                        <p class="x-small" style="margin:0 0 .25rem"><strong>{{ $label }} ({{ $people->count() }}):</strong></p>
                        @if ($people->isEmpty())
                            <p class="x-small" style="margin:0">Nobody.</p>
                        @else
                            <ul class="x-small" style="margin:0;padding-left:1.25rem">
                                @foreach ($people as $person)
                                    <li><a class="x-link" href="{{ route('admin.members.show', $person) }}">{{ $person->full_name }}</a></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endforeach
            </section>
        @endforeach
    </div>
@endsection
