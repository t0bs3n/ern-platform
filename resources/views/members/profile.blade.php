@extends('layouts.site', ['nav' => 'members', 'title' => 'My details'])

@section('content')
    <section class="hero-section x-short">
        <div class="container-ern">
            <div style="max-width:64rem">
                <nav aria-label="Breadcrumb"><ol class="x-crumbs"><li><a href="{{ route('members') }}">Member area</a></li><li aria-current="page">My details</li></ol></nav>
                <h1>My details</h1>
                <p>Keep your entry in the member list up to date yourself. No new application is needed.</p>
            </div>
        </div>
    </section>
    <div class="container-ern content-wrap x-stack" style="max-width:48rem">
        @if (session('status'))
            <div class="x-card" role="status"><p class="x-small" style="margin:0">{{ session('status') }}</p></div>
        @endif

        <div class="x-card x-profile">
            <h2 class="x-card-h">Photo</h2>
            <div class="x-row">
                <span class="x-av x-org" style="width:5rem;height:5rem;font-size:1.5rem">@if ($member->hasPhoto())<img src="{{ route('members.profile.photo') }}" alt="Your photo" width="400" height="400">@else<span aria-hidden="true">{{ $member->initials() }}</span>@endif</span>
                <form method="POST" action="{{ route('members.profile.photo.store') }}" enctype="multipart/form-data" novalidate style="flex:1">
                    @csrf
                    <x-field name="photo" label="Choose a photo" type="file" accept="image/jpeg,image/png" help="Optional. JPG or PNG, up to 5 MB. We make it small and remove location and camera data. Signed-in members see it in the directory and on your page if you are listed." />
                    <button class="btn btn-outline" type="submit">Save the photo</button>
                </form>
            </div>
            @if ($member->hasPhoto())
                <form method="POST" action="{{ route('members.profile.photo.destroy') }}" style="margin-top:.75rem">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline" type="submit">Remove the photo</button>
                </form>
            @endif
        </div>

        <form class="x-card x-profile" method="POST" action="{{ route('members.profile.update') }}" novalidate>
            @csrf
            @method('PUT')
            <h2 class="x-card-h">My details</h2>
            <p class="x-small" id="my-membership">Your membership: {{ $member->membership_kind ? $member->membership_kind->label().($member->honorary ? ', honorary member' : '') : 'Not set yet. The board adds it.' }}</p>
            <div class="x-two">
                <x-field name="first_name" label="First name" :value="old('first_name', $member->first_name)" autocomplete="given-name" />
                <x-field name="last_name" label="Last name" :value="old('last_name', $member->last_name)" autocomplete="family-name" />
            </div>
            <x-field name="institution" label="University or organization" :value="old('institution', $member->institution)" autocomplete="organization" />
            <x-field name="country" label="Country" :value="old('country', $member->country)" autocomplete="country-name" />
            <x-field name="city" label="City" :value="old('city', $member->city)" autocomplete="address-level2" help="Only you and the admins see your city." />
            <x-select name="career_stage" label="Status" :options="\App\Models\User::CAREER_STAGES" :value="old('career_stage', $member->career_stage)" />
            <x-textarea name="interests" label="Research interests" rows="3" :value="old('interests', $member->interests)" help="Keywords, separated by commas." />
            <x-field name="orcid" label="ORCID iD" :value="old('orcid', $member->orcid)" help="In the form 0000-0000-0000-0000." />
            <x-field name="discord_name" label="Discord name" :value="old('discord_name', $member->discord_name)" />

            {{-- Only this form flashes first_name. A box left empty is not flashed at all, so after an error here it stays empty; after an error in another form the saved value shows. --}}
            @php($detailsSent = array_key_exists('first_name', session()->getOldInput()))
            <h2 class="x-card-h" style="margin-top:1.5rem">Visibility</h2>
            <p class="x-small x-muted">Signed-in members see your name, career stage, institution, country, research interests and ORCID iD. Never your e-mail address.</p>
            @foreach ([
                'listed_in_directory' => 'Show me in the member directory',
                'open_to_collaboration' => 'I am open to collaboration requests',
                'members_may_write' => 'Members may write to me',
                'show_discord_in_directory' => 'Show my Discord name in the member directory',
            ] as $field => $label)
                <label class="x-check" for="f-{{ $field }}"><input type="checkbox" id="f-{{ $field }}" name="{{ $field }}" value="1" @if ($field === 'members_may_write') aria-describedby="f-members_may_write-help" @endif @checked($detailsSent ? old($field) : $member->{$field})><span>{{ $label }}</span></label>
                @if ($field === 'listed_in_directory' && $atlasPerson)
                    <p class="x-small x-muted">If you switch this off, your link to the atlas is removed.</p>
                @endif
                @if ($field === 'members_may_write')
                    <p class="x-small x-muted" id="f-members_may_write-help">If you are listed and open to collaboration, other members can write to you with a form on your page. Your e-mail address stays private until you answer. Switch this off to stay listed without getting messages.</p>
                @endif
            @endforeach
            @if (\App\Models\TeamMember::linkedTo($member))
                <label class="x-check" for="f-show_photo_on_about"><input type="checkbox" id="f-show_photo_on_about" name="show_photo_on_about" value="1" aria-describedby="f-show_photo_on_about-help @if (\App\Models\TeamMember::shownPubliclyOf($member))f-show_photo_on_about-shown @endif" @checked($detailsSent ? old('show_photo_on_about') : $member->show_photo_on_about)><span>Show my photo on About Us</span></label>
                <p class="x-small x-muted" id="f-show_photo_on_about-help">About Us is public. Your name and institution are shown there because you are on the board or a volunteer.</p>
                @if (\App\Models\TeamMember::shownPubliclyOf($member))
                    <p class="x-small x-muted" id="f-show_photo_on_about-shown">You are on About Us: your name and institution are shown there publicly.</p>
                @endif
            @endif

            <h2 class="x-card-h" style="margin-top:1.5rem">General Assembly</h2>
            <label class="x-check" for="f-invite_by_post"><input type="checkbox" id="f-invite_by_post" name="invite_by_post" value="1" aria-describedby="f-invite_by_post-help" @checked($detailsSent ? old('invite_by_post') : $member->invite_by_post)><span>Send assembly invitations by post, not by e-mail</span></label>
            <p class="x-small x-muted" id="f-invite_by_post-help">Under the statutes (§ 13 (4)) an e-mail is enough unless you exclude it. If you switch this on, the board invites you by letter to the address it has for you. The platform does not store postal addresses: if the board may not have yours, write to board@esportsresearch.net.</p>
            <button class="btn btn-primary" type="submit" style="margin-top:.75rem">Save changes</button>
        </form>

        <form class="x-card x-profile" method="POST" action="{{ route('members.profile.email') }}" novalidate>
            @csrf
            <h2 class="x-card-h">E-mail address</h2>
            <p class="x-small">Your address: <strong>{{ $member->email }}</strong></p>
            @if ($member->pending_email)
                <p class="x-small x-muted">Waiting for confirmation since {{ $member->pending_email_requested_at?->format('j F Y, H:i') }} UTC: {{ $member->pending_email }}</p>
            @endif
            <x-field name="new_email" label="New e-mail address" type="email" :value="old('new_email')" autocomplete="email" />
            <x-field name="current_password" label="Current password" type="password" autocomplete="current-password" />
            <button class="btn btn-outline" type="submit">Change e-mail address</button>
        </form>

        <form class="x-card x-profile" method="POST" action="{{ route('members.profile.password') }}" novalidate>
            @csrf
            @method('PUT')
            <h2 class="x-card-h">Change password</h2>
            <p class="x-small">Afterwards you stay signed in here and are signed out everywhere else.</p>
            <x-field name="current_password" id="f-pw-current" bag="updatePassword" label="Current password" type="password" autocomplete="current-password" />
            <x-field name="password" id="f-pw-new" bag="updatePassword" label="New password" type="password" autocomplete="new-password" help="At least 12 characters." />
            <x-field name="password_confirmation" id="f-pw-repeat" bag="updatePassword" label="Repeat the password" type="password" autocomplete="new-password" />
            <button class="btn btn-outline" type="submit">Change password</button>
        </form>

        <form class="x-card x-profile" method="POST" action="{{ route('members.profile.other-sessions') }}" novalidate>
            @csrf
            <h2 class="x-card-h">Signed in elsewhere</h2>
            <p class="x-small">Signed in on a shared or lost computer? Sign out there from here. You stay signed in on this device.</p>
            <x-field name="password" id="f-so-password" bag="otherSessions" label="Current password" type="password" autocomplete="current-password" />
            <button class="btn btn-outline" type="submit">Sign out my other sessions</button>
        </form>

        <div class="x-card">
            <h2 class="x-card-h">Two-factor sign-in</h2>
            @if ($member->hasEnabledTwoFactorAuthentication())
                <p class="x-small">On since {{ $member->two_factor_confirmed_at->format('j F Y') }}.</p>
                <a class="x-link" href="{{ route('two-factor.show') }}">Manage two-factor sign-in</a>
            @else
                <p class="x-small">Off. Add a code from an authenticator app to your password when you sign in.</p>
                <a class="btn btn-outline x-btn-sm" href="{{ route('two-factor.show') }}">Set up two-factor sign-in</a>
            @endif
        </div>

        @if ($claims->isNotEmpty())
            @include('members._claims')
        @endif

        @include('members._atlas')

        <div class="x-card">
            <h2 class="x-card-h">Download my data</h2>
            <p class="x-small">A file with the data the platform stores about you. The privacy policy lists what is not in it. Ask the board for the lecture team's internal notes.</p>
            <a class="btn btn-outline x-btn-sm" href="{{ route('members.profile.data') }}">Download my data</a>
        </div>

        @if ($member->membership_end_requested_at)
            <div class="x-card">
                <h2 class="x-card-h">End my membership</h2>
                <p class="x-small">You left ERN on {{ $member->membership_end_requested_at->copy()->setTimezone(config('ern.event_timezone'))->format('j F Y') }}.</p>
                <p class="x-small">Your account is anonymized within one month.</p>
            </div>
        @else
        <form class="x-card" method="POST" action="{{ route('members.profile.end') }}" novalidate>
            @csrf
            <h2 class="x-card-h">End my membership</h2>
            <p class="x-small">Sending this ends your ERN membership. The board does not have to agree and there is no notice period (§ 6 of the statutes). The board confirms by e-mail. Within one month your account is anonymized: your name and contact details are removed from the platform. Your name stays where it belongs to a record: attendance and candidates of a General Assembly, submissions and lectures.</p>
            <label class="x-check" for="f-confirm"><input type="checkbox" id="f-confirm" name="confirm" value="1" @error('confirm') aria-invalid="true" aria-describedby="f-confirm-err" @enderror><span>I want to end my ERN membership</span></label>
            <x-field-error name="confirm" id="f-confirm" />
            <div style="margin-top:.75rem"><button class="btn btn-outline" type="submit">End my membership</button></div>
        </form>
        @endif
    </div>
@endsection
