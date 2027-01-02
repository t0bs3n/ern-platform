@extends('admin.layout', ['tab' => 'members', 'pageTitle' => 'Members | Admin area'])

@section('panel')
    <div>
        <h2 class="x-h2">Applications to confirm</h2>
        @if ($open->isEmpty())
            <p class="x-muted">No applications wait for the board.</p>
        @else
            <p class="x-small x-muted">The platform does not check who an applicant is. Before approving a well-known name, make sure the address belongs to that person.</p>
            <ul class="x-list">
                @foreach ($open as $application)
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Applied on {{ $application->created_at->format('j F Y') }}</span>
                                <span class="x-item-title">{{ $application->first_name }} {{ $application->last_name }}</span>
                                <span class="x-item-by">{{ $application->career_stage }} · {{ $application->institution }} · {{ $application->country }}</span>
                                <span class="x-item-by">{{ $application->email }}</span>
                            </div>
                            <form method="POST" action="{{ route('admin.members.applications.approve', $application) }}">
                                @csrf
                                @php $kindError = $errors->first('kind_'.$application->id); @endphp
                                <fieldset class="x-fieldset" id="f-kind-{{ $application->id }}" @if ($kindError) aria-describedby="f-kind-{{ $application->id }}-err" @endif>
                                    <legend class="x-small">Kind of membership</legend>
                                    @foreach (\App\Members\MembershipKind::cases() as $kind)
                                        <label class="x-check" for="kind-{{ $application->id }}-{{ $kind->value }}">
                                            <input type="radio" id="kind-{{ $application->id }}-{{ $kind->value }}" name="kind" value="{{ $kind->value }}">
                                            <span>{{ $kind->label() }}</span>
                                        </label>
                                    @endforeach
                                    @if ($kindError)
                                        @php \App\Support\FormErrorTargets::mark('f-kind-'.$application->id) @endphp
                                        <p class="x-err" id="f-kind-{{ $application->id }}-err">{{ $kindError }}</p>
                                    @endif
                                </fieldset>
                                <button class="btn btn-primary x-btn-sm" type="submit">Approve<span class="x-vh"> {{ $application->first_name }} {{ $application->last_name }}</span></button>
                            </form>
                            <form method="POST" action="{{ route('admin.members.applications.decline', $application) }}">
                                @csrf
                                <button class="btn btn-outline x-btn-sm" type="submit">Decline<span class="x-vh"> {{ $application->first_name }} {{ $application->last_name }}</span></button>
                            </form>
                        </div>
                        <details class="x-small">
                            <summary>Someone else used this address<span class="x-vh"> ({{ $application->first_name }} {{ $application->last_name }})</span></summary>
                            <p class="x-muted">If the person writes that they did not apply, delete the application. No e-mail goes out, and it cannot be undone.</p>
                            <form method="POST" action="{{ route('admin.members.applications.destroy', $application) }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-outline x-btn-sm" type="submit">Delete without an e-mail<span class="x-vh">: {{ $application->first_name }} {{ $application->last_name }}</span></button>
                            </form>
                        </details>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    @if ($approved->isNotEmpty() || $declined->isNotEmpty())
        <div>
            <h2 class="x-h2">Decided in the last {{ \App\Models\MembershipApplication::KEEP_DECLINED_DAYS }} days</h2>
            <ul class="x-list">
                @foreach ($approved as $decision)
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Applied on {{ $decision->applied_at->format('j F Y') }}</span>
                                <span class="x-item-title">{{ filled($decision->member?->full_name) ? $decision->member->full_name : 'A member who has since left' }}</span>
                            </div>
                            <span class="x-tag"><x-icon name="check" />{{ $decision->email_sent_at ? 'Approved, welcome e-mail sent' : 'Approved, welcome e-mail not sent' }}</span>
                        </div>
                    </li>
                @endforeach
                @foreach ($declined as $application)
                    <li class="x-item">
                        <div class="x-item-row x-admrow">
                            <div class="x-item-main">
                                <span class="x-item-meta">Applied on {{ $application->created_at->format('j F Y') }}</span>
                                <span class="x-item-title">{{ $application->first_name }} {{ $application->last_name }}</span>
                            </div>
                            <span class="x-tag x-grey">Declined</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div style="min-width:0">
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">Member list</h2>
            <div class="x-row">
                <a class="x-link" href="{{ route('admin.members.by-post') }}">Invite in writing ({{ $byPostCount }})</a>
                <a class="x-link" href="{{ route('admin.members.mailings.index') }}">E-mails to all members</a>
                <form method="POST" action="{{ route('admin.members.export') }}">
                    @csrf
                    <p class="x-small x-muted" id="export-note" style="margin:0 0 .5rem;max-width:22rem">The file holds e-mail addresses. Keep it on your own computer, do not forward it, and delete it when you are done, after 30 days at the latest.</p>
                    <button class="btn btn-outline x-btn-sm" type="submit" aria-describedby="export-note">Export the list</button>
                </form>
            </div>
        </div>
        <form method="GET" id="members-search" action="{{ route('admin.members.index') }}" class="x-search" role="search" style="margin-bottom:.75rem">
            <x-icon name="search" />
            <label class="x-vh" for="members-q">Search by name, country or institution</label>
            <input id="members-q" name="q" type="search" value="{{ $q }}" placeholder="Search by name, country or institution" maxlength="100" autocomplete="off">
            <button class="btn btn-primary x-btn-sm" type="submit">Search</button>
        </form>
        <label class="x-check" for="members-kind" style="margin-bottom:1rem"><input type="checkbox" id="members-kind" name="kind" value="not-set" form="members-search" @checked($kindNotSet)><span>Kind not set</span></label>
        <p class="x-filterline">
            <span>{{ $q !== '' || $kindNotSet ? $members->total().' of '.$memberTotal.' members' : $memberTotal.($memberTotal === 1 ? ' member' : ' members') }}</span>
            @if ($q !== '' || $kindNotSet)<a class="x-link" href="{{ route('admin.members.index') }}">Clear the search</a>@endif
        </p>
        @if ($members->isEmpty())
            <div class="x-empty">No member found.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable">
                    <thead><tr><th>Name</th><th>Status</th><th>Country</th><th>Kind</th><th>Role on the platform</th><th><span class="x-vh">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($members as $member)
                            <tr>
                                <td><a class="x-link" href="{{ route('admin.members.show', $member) }}" tabindex="-1">{{ $member->full_name }}</a>
                                    @if ($member->membership_end_requested_at)
                                        <span class="x-tag x-grey" style="display:block;width:max-content;margin-top:.25rem">Left on {{ $member->membership_end_requested_at->copy()->setTimezone(config('ern.event_timezone'))->format('j F Y') }}</span>
                                    @endif
                                </td>
                                <td>{{ $member->career_stage }}</td>
                                <td>{{ $member->country }}</td>
                                <td>{{ $member->membership_kind?->short() ?? 'Not set' }}{{ $member->honorary ? ', honorary' : '' }}</td>
                                <td>{{ $member->roles->sortBy(fn ($r) => array_search($r->role, \App\Enums\Role::cases(), true))->map(fn ($r) => $r->role->label())->implode(', ') }}</td>
                                <td><a class="x-link" href="{{ route('admin.members.show', $member) }}">Edit rights<span class="x-vh"> of {{ $member->full_name }}</span></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($members->hasPages())
                <nav class="news-pagination" aria-label="Member list pages">
                    @if (! $members->onFirstPage())<a class="page-numbers" href="{{ $members->previousPageUrl() }}" rel="prev">Previous</a>@endif
                    <span class="page-numbers current" aria-current="page"><span class="x-vh">Page </span>{{ $members->currentPage() }}</span>
                    @if ($members->hasMorePages())<a class="page-numbers" href="{{ $members->nextPageUrl() }}" rel="next">Next</a>@endif
                </nav>
            @endif
        @endif
    </div>
@endsection
