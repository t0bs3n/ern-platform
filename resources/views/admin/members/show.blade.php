@extends('admin.layout', ['tab' => 'members', 'pageTitle' => $member->full_name.' | Admin area'])

@section('panel')
    <div class="x-cols">
        <div class="x-card">
            <h2 class="x-card-h">{{ $member->full_name }}</h2>
            <dl class="x-facts x-small">
                <div><dt>Status</dt><dd>{{ $member->career_stage ?: 'Not given' }}</dd></div>
                <div><dt>Institution</dt><dd>{{ $member->institution ?: 'Not given' }}</dd></div>
                <div><dt>Country</dt><dd>{{ $member->country ?: 'Not given' }}</dd></div>
                <div><dt>City</dt><dd>{{ $member->city ?: 'Not given' }}</dd></div>
                <div><dt>Member since</dt><dd>{{ $member->approved_at->format('j F Y') }}</dd></div>
            </dl>
        </div>

        @can('manage-members')
        <form class="x-card" method="POST" action="{{ route('admin.members.kind', $member) }}" novalidate>
            @csrf
            @method('PUT')
            @if ($onBoard ?? false)
                <p class="x-small" role="note" id="board-warning"><strong>This member is on the board. The office ends with the ordinary membership (statutes § 9 (2)). Update About Us.</strong></p>
            @endif
            <h2 class="x-card-h">Kind of membership</h2>
            @php
                $kindError = $errors->first('kind') ?: $errors->first('honorary');
                $kindFailed = $errors->has('kind') || $errors->has('honorary');
                $currentKind = old('kind', $kindFailed ? null : $member->membership_kind?->value);
                $currentHonorary = $kindFailed ? (bool) old('honorary') : (bool) $member->honorary;
            @endphp
            @if ($ordinarySince ?? null)
                <p class="x-small" id="ordinary-since">Ordinary member since {{ $ordinarySince['applied'] }}, by the General Assembly of {{ $ordinarySince['assembly'] }}.</p>
            @endif
            <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($member, \App\Members\SetMembershipKind::FORM_COLUMNS) }}">
            <fieldset class="x-fieldset" id="f-kind" @if ($kindError) aria-describedby="f-kind-err" @endif>
                <legend>Kind of membership</legend>
                @foreach (\App\Members\MembershipKind::cases() as $kind)
                    <label class="x-check" for="kind-{{ $kind->value }}">
                        <input type="radio" id="kind-{{ $kind->value }}" name="kind" value="{{ $kind->value }}" @checked($currentKind === $kind->value)>
                        <span>{{ $kind->label() }}</span>
                    </label>
                @endforeach
                <label class="x-check" for="kind-not-set">
                    <input type="radio" id="kind-not-set" name="kind" value="" @checked($currentKind === null || $currentKind === '')>
                    <span>Not set</span>
                </label>
                <label class="x-check" for="kind-honorary">
                    <input type="checkbox" id="kind-honorary" name="honorary" value="1" @checked($currentHonorary)>
                    <span>Honorary member</span>
                </label>
                @if ($kindError)
                    @php \App\Support\FormErrorTargets::mark('f-kind') @endphp
                    <p class="x-err" id="f-kind-err">{{ $kindError }}</p>
                @endif
            </fieldset>
            <p class="x-small x-muted">Only ordinary members vote at the General Assembly and can be elected to the board (statutes § 15, § 9). Honorary members keep their kind.</p>
            <button class="btn btn-primary" type="submit">Save the kind of membership</button>
        </form>
        @endcan

        @can('manage-members')
        <form class="x-card" method="POST" action="{{ route('admin.members.by-post.update', $member) }}" novalidate>
            @csrf
            @method('PUT')
            <h2 class="x-card-h">General Assembly</h2>
            <p class="x-small" id="by-post-state">{{ $member->invite_by_post ? 'On since '.($member->invite_by_post_at?->format('j F Y') ?? 'an unknown date').'.' : 'Off.' }}</p>
            <label class="x-check" for="by-post"><input type="checkbox" id="by-post" name="invite_by_post" value="1" aria-describedby="by-post-help" @checked($member->invite_by_post)><span>Send assembly invitations by post, not by e-mail</span></label>
            <p class="x-small x-muted" id="by-post-help">Only for a member who excluded e-mail by letter or e-mail to the board, or whose address the mail server refuses.</p>
            <button class="btn btn-primary" type="submit">Save the invitation choice</button>
        </form>
        @endcan

        @can('administer')
            @if ($atlasPerson ?? null)
                <div class="x-card">
                    <h2 class="x-card-h">Page in the atlas</h2>
                    <p class="x-small">The member said "This is me" on the page of {{ $atlasPerson->name }}@if (filled($atlasPerson->institution)), {{ $atlasPerson->institution }}@endif. Nobody checked it.</p>
                    <form method="POST" action="{{ route('admin.members.atlas.destroy', $member) }}">
                        @csrf
                        @method('DELETE')
                        <p class="x-small x-muted">Remove the link if it is the wrong person, and write to the member. The member can link again.</p>
                        <button class="btn btn-outline" type="submit">Remove the link</button>
                    </form>
                </div>
            @endif
        @endcan

        <div class="x-card">
            <h2 class="x-card-h">End of membership</h2>
            @if ($errors->first('end'))
                @php \App\Support\FormErrorTargets::mark('f-end-err') @endphp
                <p class="x-err" id="f-end-err">{{ $errors->first('end') }}</p>
            @endif
            @if ($member->membership_end_requested_at)
                <p class="x-small">Left on {{ $member->membership_end_requested_at->copy()->setTimezone(config('ern.event_timezone'))->format('j F Y') }}</p>
                <form method="POST" action="{{ route('admin.members.end-request.destroy', $member) }}">
                    @csrf
                    @method('DELETE')
                    <p class="x-small x-muted" style="margin-bottom:.5rem">Only if the request was sent by mistake and the member withdrew it at once. The membership continues.</p>
                    <button class="btn btn-outline" type="submit">Mark as handled</button>
                </form>
            @endif
            @can('administer')
                @if ($member->hasRole(\App\Enums\Role::Admin, \App\Enums\Role::FinalEditor))
                    <p class="x-small">Give the role to someone else first.</p>
                @else
                    <p class="x-small x-muted">For a member who has left: by the request on the platform, or by letter or e-mail to the board.</p>
                    <a class="btn btn-outline" href="{{ route('admin.members.end', $member) }}">End membership</a>
                @endif
            @endcan
        </div>

        @can('administer')
            <form class="x-card" method="POST" action="{{ route('admin.members.roles', $member) }}" novalidate>
                @csrf
                @method('PUT')
                <div class="x-row x-between" style="margin-bottom:.75rem">
                    <h2 class="x-card-h" style="margin:0">Rights of {{ $member->full_name }}</h2>
                    <a class="x-link" href="{{ route('admin.members.index') }}">Close</a>
                </div>
                @php
                    $held = $member->roles->map(fn ($r) => $r->role)->all();
                    $rolesError = $errors->first('roles') ?: ($errors->first('roles.*') ?: ($errors->first('shown') ?: $errors->first('shown.*')));
                @endphp
                @foreach ($held as $role)
                    <input type="hidden" name="shown[]" value="{{ $role->value }}">
                @endforeach
                <fieldset class="x-fieldset" id="f-roles" @if ($rolesError) aria-describedby="f-roles-err" @endif>
                    <legend class="x-vh">Roles</legend>
                    @foreach (\App\Enums\Role::cases() as $role)
                        <label class="x-check" for="role-{{ $role->value }}">
                            <input type="checkbox" id="role-{{ $role->value }}" name="roles[]" value="{{ $role->value }}"
                                @checked(in_array($role, $held, true)) @disabled($role === \App\Enums\Role::Member)>
                            <span><strong>{{ $role->label() }}</strong><br><small class="x-muted">{{ $role->description() }}</small></span>
                        </label>
                    @endforeach
                    @if ($rolesError)
                        @php \App\Support\FormErrorTargets::mark('f-roles') @endphp
                        <p class="x-err" id="f-roles-err">{{ $rolesError }}</p>
                    @endif
                </fieldset>
                <button class="btn btn-primary" type="submit" style="margin-top:1rem">Save the rights</button>
            </form>
            <div class="x-card">
                <h2 class="x-card-h">Two-factor sign-in</h2>
                @if ($member->hasEnabledTwoFactorAuthentication())
                    <p class="x-small">On since {{ $member->two_factor_confirmed_at->format('j F Y') }}.</p>
                @else
                    <p class="x-small">Not set up.</p>
                @endif
                @if ($member->is(auth()->user()))
                    <p class="x-small x-muted">Change your own two-factor sign-in under My details.</p>
                    <a class="x-link" href="{{ route('two-factor.show') }}">My two-factor sign-in</a>
                @elseif ($member->hasEnabledTwoFactorAuthentication())
                    <form method="POST" action="{{ route('admin.members.two-factor.destroy', $member) }}">
                        @csrf
                        @method('DELETE')
                        <p class="x-small x-muted">For a member who lost their phone and their recovery codes. They then sign in with the password alone. An admin sets it up again at the next sign-in.</p>
                        <button class="btn btn-outline" type="submit">Remove two-factor sign-in</button>
                    </form>
                @endif
            </div>
        @else
            <div class="x-card">
                <h2 class="x-card-h">Rights of {{ $member->full_name }}</h2>
                <p class="x-small">{{ $member->roles->map(fn ($r) => $r->role->label())->implode(', ') }}</p>
            </div>
        @endcan
    </div>
@endsection
