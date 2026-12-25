@extends('admin.layout', ['pageTitle' => $tab === 'overview' ? 'Admin area' : $label.' | Admin area'])

@section('panel')
    @if ($tab === 'system')
        @include('admin.system._nav', ['part' => 'system'])
        <div class="x-card">
            <h2 class="x-card-h">System</h2>
            <dl class="x-facts x-small">
                <div><dt>Version</dt><dd>{{ $version }}</dd></div>
                <div><dt>Environment</dt><dd>{{ $environment }}</dd></div>
                <div><dt>Last scheduled run</dt><dd>
                    @if ($lastScheduledRun)
                        {{ $lastScheduledRun->setTimezone('UTC')->format('j F Y, H:i') }} UTC
                    @else
                        Not yet. The scheduler has not run.
                    @endif
                </dd></div>
                <div><dt>Newest backup</dt><dd>
                    @if ($newestBackup)
                        {{ $newestBackup->utc()->format('j F Y, H:i') }} UTC
                    @else
                        None yet.
                    @endif
                </dd></div>
                <div><dt>Database clock</dt><dd>{{ $databaseClock['text'] }}</dd></div>
                <div><dt>E-mails from the forms today</dt><dd>{{ $formMails }}</dd></div>
                <div><dt>Atlas</dt><dd>{{ ucfirst($atlas) }}</dd></div>
                <div><dt>Encrypted copy</dt><dd>
                    @if ($backupCopy['sealedAt'])
                        {{ $backupCopy['sealedAt']->utc()->format('j F Y, H:i') }} UTC
                    @elseif (! $backupCopy['keySet'])
                        Not set up: no backup public key.
                    @else
                        None yet.
                    @endif
                </dd></div>
                <div><dt>Sent off-site</dt><dd>
                    @if ($backupCopy['sentAt'])
                        {{ $backupCopy['sentAt']->utc()->format('j F Y, H:i') }} UTC
                    @elseif (! $backupCopy['storageSet'])
                        Not set up.
                    @else
                        Not yet.
                    @endif
                </dd></div>
                @if ($backupCopy['fingerprint'])
                    <div><dt>Backup public key</dt><dd>{{ $backupCopy['fingerprint'] }}</dd></div>
                @endif
            </dl>
            @if (! $databaseClock['right'])
                <p class="x-err x-small" style="margin:.75rem 0 0">The database clock is not set to UTC, so times can be stored wrongly. Tell the person who maintains the platform.</p>
            @endif
            @if ($backupOverdue)
                <p class="x-err x-small" style="margin:.75rem 0 0">{{ $newestBackup ? 'The newest backup is older than a day. Check the scheduled job.' : 'There is no backup yet. Check the scheduled job.' }}</p>
            @endif
            @foreach ([['sealProblem', 'sealProblemAt'], ['sendProblem', 'sendProblemAt']] as [$problem, $problemAt])
                @if ($backupCopy[$problem])
                    <p class="x-err x-small" style="margin:.75rem 0 0">{{ $backupCopy[$problem] }}@if ($backupCopy[$problemAt]) ({{ $backupCopy[$problemAt]->utc()->format('j F Y, H:i') }} UTC)@endif</p>
                @endif
            @endforeach
            @if ($backupCopy['cleanupProblemAt'])
                <p class="x-err x-small" style="margin:.75rem 0 0">Old copies at the off-site storage could not be deleted ({{ $backupCopy['cleanupProblemAt']->utc()->format('j F Y, H:i') }} UTC). They stay until the next successful send.</p>
            @endif
            @if ($backupCopy['overdue'])
                <p class="x-err x-small" style="margin:.75rem 0 0">{{ $backupCopy['overdue'] }}.</p>
            @endif
            <p class="x-small" style="margin:.75rem 0 0">The platform sees your internet address as {{ $address }}.</p>
            <form method="POST" action="{{ route('admin.system.test-mail') }}" style="margin-top:1rem">
                @csrf
                <button class="btn btn-outline x-btn-sm" type="submit">Send me a test e-mail</button>
                <p class="x-small x-muted" style="margin:.5rem 0 0">It goes to your own address and shows whether the platform can send e-mail.</p>
            </form>
        </div>
        <div class="x-card" style="margin-top:1rem">
            <h2 class="x-card-h">PHP limits</h2>
            <div class="x-table" style="margin-bottom:0">
            <table class="x-plaintable" style="min-width:0">
                <thead><tr><th scope="col">Setting</th><th scope="col">In effect</th><th scope="col">Needed</th><th scope="col">Result</th></tr></thead>
                <tbody>
                    @foreach ($phpLimits as $limit)
                        <tr>
                            <td>{{ $limit['name'] }}</td>
                            <td>{{ $limit['actual'] }}</td>
                            <td>{{ $limit['needed'] }}</td>
                            <td>@if ($limit['enough']) enough @else <span class="x-err">too low</span> @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
            <p class="x-small x-muted" style="margin:.75rem 0 0">all-inkl reads <code>.user.ini</code> with a delay of up to 5 minutes after an upload.</p>
        </div>
        @if ($lastRestoreAt)
            <div class="x-card" style="margin-top:1rem">
                <h2 class="x-card-h">Last restore</h2>
                <p class="x-small" style="margin:0">Restored {{ $lastRestoreFile }} on {{ $lastRestoreAt->setTimezone('UTC')->format('j F Y, H:i') }} UTC.</p>
                <p class="x-small" style="margin:.25rem 0 0">Ended memberships applied again: {{ $lastRestoreReapplied }}.</p>
                <h3 style="margin:1rem 0 .5rem;font-size:1rem;font-weight:600">Roles that differ from before the restore</h3>
                @if ($roleDifferences->isEmpty())
                    <p class="x-small x-muted" style="margin:0">No role except Member differs from before the restore.</p>
                @else
                    <ul class="x-list">
                        @foreach ($roleDifferences as $difference)
                            @php
                                $labels = fn (array $words) => collect($words)->map(fn ($w) => \App\Enums\Role::tryFrom($w)?->label())->filter()->implode(', ') ?: 'none';
                                $ended = $difference->member === null || $difference->member->membership_ended_at !== null;
                            @endphp
                            <li class="x-item x-slim">
                                <div class="x-item-main">
                                    @if ($ended)
                                        <span class="x-item-title" style="font-size:.9375rem">A member who has since left</span>
                                    @else
                                        <a class="x-item-title" style="font-size:.9375rem" href="{{ route('admin.members.show', $difference->member_id) }}">{{ $difference->member->first_name }} {{ $difference->member->last_name }}</a>
                                    @endif
                                    <span class="x-item-by">Before: {{ $labels($difference->before()) }}. Now: {{ $labels($difference->after()) }}.</span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <p class="x-small x-muted" style="margin:.75rem 0 0">Check each change. Give or remove the role again under Members if it is wrong. Ask members who changed their password after the backup was made to change it again.</p>
                @endif
            </div>
        @endif
    @elseif ($tab === 'overview')
        <div>
            <h2 class="x-h2">Needs attention</h2>
            @if (empty($attention))
                <p class="x-muted">Nothing waits for you at the moment.</p>
            @else
                <ul class="x-list">
                    @foreach ($attention as $item)
                        <li class="x-item x-slim">
                            <div class="x-item-row x-admrow">
                                <div class="x-item-main"><span class="x-item-title" style="font-size:.9375rem">{{ $item['text'] }}</span><span class="x-item-by">Owner: {{ $item['owner'] }}</span></div>
                                <a class="btn btn-outline x-btn-sm" href="{{ $item['url'] }}">{{ $item['action'] }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
        @if (! empty($tiles))
            <div class="x-things x-four">
                @foreach ($tiles as $tile)
                    <a class="x-card x-thing" href="{{ $tile['url'] }}"><b>{{ $tile['count'] }}</b><span>{{ $tile['label'] }}</span></a>
                @endforeach
            </div>
        @endif
        <div class="x-two" style="gap:1.5rem;align-items:start">
            <div class="x-card">
                <h2 class="x-card-h">Who sees what</h2>
                <dl class="x-facts x-small">
                    @foreach ([
                        ['Board', 'Everything in this area'],
                        ['Conference team', 'Submissions, reviewers, program and sponsors'],
                        ['Reviewers', 'Their assigned abstracts, with comments and a recommendation'],
                        ['Final editor', 'One person for all submissions. Gives the final result and the feedback to the authors'],
                        ['Admin', 'Also sets the rights of the other members'],
                        ['Database Lead', 'The database queue and the reading lists'],
                        ['Lecture team', 'Proposals, the autumn program and the teaching units'],
                        ['Editors', 'News and notices'],
                        ['Ombudsperson', 'Concerns only. They never appear in this area.'],
                    ] as [$who, $what])
                        <div style="grid-template-columns:9rem minmax(0,1fr)"><dt>{{ $who }}</dt><dd>{{ $what }}</dd></div>
                    @endforeach
                </dl>
            </div>
            @if ($comingUp->isNotEmpty())
                <div class="x-card">
                    <h2 class="x-card-h">Coming up</h2>
                    <ul class="x-admlist">
                        @foreach ($comingUp as $entry)
                            <li><span>{{ $entry->title }} <small class="x-muted">{{ $entry->whenText() }}</small></span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    @else
        <div>
            <h2 class="x-h2">{{ $label }}</h2>
            <p class="x-muted">This part of the admin area is being built.</p>
        </div>
    @endif
@endsection
