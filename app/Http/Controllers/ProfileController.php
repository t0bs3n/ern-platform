<?php

namespace App\Http\Controllers;

use App\Atlas\People;
use App\Conference\AuthorClaims;
use App\Conference\MemberAgenda;
use App\Conference\MemberSubmissions;
use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Http\Requests\ProfileRequest;
use App\Mail\ConfirmNewEmail;
use App\Mail\EmailChanged;
use App\Mail\MembershipEndRequested;
use App\Members\AtlasLink;
use App\Members\EmailChangeLink;
use App\Members\EndSessions;
use App\Members\InviteByPost;
use App\Members\MembershipKind;
use App\Members\ProfilePhoto;
use App\Members\StillMember;
use App\Models\AssemblyAttendance;
use App\Models\LectureProposal;
use App\Models\MemberAdminLog;
use App\Models\MembershipDecision;
use App\Models\TeamMember;
use App\Models\TeamSignIn;
use App\Models\User;
use App\Rules\SendableAddress;
use App\Support\Input;
use App\Support\OneAtATime;
use App\Teaching\ProposalStatus;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use Throwable;

/**
 * A member's own profile (R1-12). Every action works on the signed-in member only:
 * no address here carries another member's id. Routes carry auth and can:use-member-area.
 */
class ProfileController extends Controller
{
    /** R5-42: with another address the platform would no longer know the submission as the member's own, and they could open its reviews. */
    public const OWN_SUBMISSION = 'Your address stays as it was. You belong to the review team, and another member submitted an abstract that carries your present address. With another address you could see who reviews it. You can change your address once that submission is deleted after the conference. Write to the board if you need it sooner.';

    public function show(Request $request): View
    {
        $person = AtlasLink::personOf($request->user());
        $view = view('members.profile', [
            'member' => $request->user(), 'claims' => AuthorClaims::forMember($request->user()),
            'atlasPerson' => $person, 'atlasPublic' => $person !== null && People::isPublic($person),
        ]);

        // A photo above the hosting's upload size never reaches the photo address (the framework refuses it first), so the
        // refusal comes back as this fixed address (R8-17). Only this one word is read.
        if ($request->query('photo') === 'too-large') {
            // Shared, not given to the view alone: the field components read the shared errors.
            view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag(['photo' => ProfilePhotoController::TOO_LARGE])));
        }

        return $view;
    }

    public function update(ProfileRequest $request, InviteByPost $byPost): RedirectResponse
    {
        $member = $request->user();
        $oldName = [$member->first_name, $member->last_name];

        $member->fill($request->validated());
        $member->fill([
            'listed_in_directory' => $request->boolean('listed_in_directory'),
            'open_to_collaboration' => $request->boolean('open_to_collaboration'),
            'members_may_write' => $request->boolean('members_may_write'),
            'show_discord_in_directory' => $request->boolean('show_discord_in_directory'),
        ]);

        // A new name gets a new address, so that a former name never stays in it. A change of
        // capitals or accents only ("maja" to "Maja") keeps the address, which would be the same.
        if (Str::slug(implode(' ', $oldName)) !== Str::slug($member->first_name.' '.$member->last_name)) {
            $member->slug = User::uniqueSlug($member->first_name, $member->last_name);
        }

        // R8-18: the switch is read only while the member is linked to an About Us entry, and only for the signed-in member.
        if (TeamMember::linkedTo($member)) {
            $member->show_photo_on_about = $request->boolean('show_photo_on_about');
        }

        try {
            $unlinked = StillMember::save($member, function () use ($member): bool {
                $member->save();

                // R9-25: a link from the atlas only while the member is in the directory. A query, because the loaded member can be older.
                return ! $member->isInDirectory() && AtlasLink::remove($member->id);
            });
        } catch (QueryException|DeadlockException $e) {
            // For example an objection to the same person of the atlas in this second. Class and code only: the message holds the details.
            Log::warning('The details of a member could not be saved.', ['error' => $e::class, 'code' => $e->getCode()]);

            return redirect()->route('members.profile')->withInput($request->safe()->all() + $request->only(['listed_in_directory', 'open_to_collaboration', 'members_may_write', 'show_discord_in_directory', 'show_photo_on_about', 'invite_by_post']))
                ->with('status', 'Not saved. Please press again.');
        }

        // R8-04: read from the request on purpose, never through fill(). Only the signed-in member's own switch.
        $byPost(null, $member, $request->boolean('invite_by_post'));

        return redirect()->route('members.profile')->with('status', $unlinked
            ? 'Your details are saved. Your link to the atlas is removed, because you are not in the member directory.'
            : 'Your details are saved.');
    }

    /**
     * Asks for a new e-mail address. The answer is the same whether or not the address can be used,
     * so that the form cannot be used to find out who is a member.
     */
    public function requestEmailChange(Request $request): RedirectResponse
    {
        $request->validate([
            'new_email' => ['bail', 'required', 'string', 'max:255', 'email:rfc', new SendableAddress],
            'current_password' => ['bail', 'required', 'string', 'current_password'],
        ], [
            'new_email.required' => 'This field is needed.',
            'new_email.email' => 'Enter an e-mail address, for example you@university.edu.',
            'new_email.max' => 'This is too long.',
            'current_password.required' => 'Enter your password.',
            'current_password.string' => 'Enter your password.',
            'current_password.current_password' => 'The password is not right.',
        ]);

        $member = $request->user();
        $new = Str::lower(trim(Input::text($request->input('new_email'))));
        if (SubmissionConflicts::heldByAnotherAccount($member)) {
            return redirect()->route('members.profile')->withErrors(['new_email' => self::OWN_SUBMISSION]);
        }
        $answer = 'Check the new address. If it can be used, a link to confirm it is on its way. Your address stays as it is until you click the link.';

        // The request is noted in every case, so the profile page looks the same whether or not
        // the address is taken. A taken address simply gets no e-mail; the confirm step checks again.
        StillMember::save($member, fn () => $member->forceFill(['pending_email' => $new, 'pending_email_requested_at' => now()])->save());

        if ($new === $member->email || User::where('email', $new)->whereKeyNot($member->id)->exists()) {
            return redirect()->route('members.profile')->with('status', $answer);
        }

        // Sent after the answer, so that a free and a taken address answer alike, also in time.
        defer(function () use ($member, $new) {
            try {
                Mail::to($new)->send(new ConfirmNewEmail($member));
            } catch (Throwable $e) {
                Log::warning('The confirmation of a new e-mail address could not be sent.', ['member' => $member->id, 'error' => $e::class]);
                // Only this request: the member may have asked for another address meanwhile (R1-86).
                User::query()->whereKey($member->id)->where('pending_email', $new)->update(['pending_email' => null, 'pending_email_requested_at' => null]);
            }
        });

        return redirect()->route('members.profile')->with('status', $answer);
    }

    public function confirmEmailChange(Request $request, int $user, string $hash): Response|RedirectResponse
    {
        $member = $request->user();
        $invalid = fn () => response()->view('members.email-link-invalid', [], 403);

        if (! URL::hasValidSignature($request) || $member->id !== $user || $member->pending_email === null
            || ! hash_equals(sha1($member->pending_email), $hash)
            || $member->pending_email_requested_at?->lt(now()->subHours(EmailChangeLink::HOURS))) {
            return $invalid();
        }

        $old = $member->email;
        $new = $member->pending_email;

        if (User::where('email', $new)->whereKeyNot($member->id)->exists()) {
            $member->forceFill(['pending_email' => null, 'pending_email_requested_at' => null])->save();

            return redirect()->route('members.profile')->with('status', 'This address cannot be used. Your e-mail address stays as it was.');
        }

        try {
            $done = StillMember::save($member, function (User $locked) use ($member, $old, $new): bool {
                // Under the lock: the request may have been replaced, or a submission sent, since the page was opened.
                if ($locked->email !== $old || $locked->pending_email !== $new || SubmissionConflicts::heldByAnotherAccount($locked)) {
                    return false;
                }
                // While the old address still marks them: abstracts sent without signing in stay this member's own.
                SubmissionConflicts::linkByAddress($locked);
                $member->forceFill([
                    'email' => $new,
                    'email_verified_at' => now(),
                    'pending_email' => null,
                    'pending_email_requested_at' => null,
                ])->save();
                // Old reset links for the old address must not work any more.
                DB::table('password_reset_tokens')->whereIn('email', [$old, $new])->delete();

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return redirect()->route('members.profile')->with('status', 'This address cannot be used. Your e-mail address stays as it was.');
        }
        if (! $done) {
            return SubmissionConflicts::heldByAnotherAccount($member)
                ? redirect()->route('members.profile')->withErrors(['new_email' => self::OWN_SUBMISSION])
                : $invalid();
        }

        $request->session()->regenerate();

        try {
            Mail::to($old)->send(new EmailChanged($member));
        } catch (Throwable $e) {
            Log::warning('The notice about a changed e-mail address could not be sent.', ['member' => $member->id, 'error' => $e::class]);
        }

        return redirect()->route('members.profile')->with('status', 'Your new e-mail address is saved. Use it to sign in from now on.');
    }

    /** "Sign out my other sessions" (R1-30): the password is checked, then every other session of this member ends. */
    public function signOutOtherSessions(Request $request): RedirectResponse
    {
        $request->validateWithBag('otherSessions', [
            'password' => ['bail', 'required', 'string', 'current_password:web'],
        ], [
            'password.required' => 'Enter your password.',
            'password.string' => 'Enter your password.',
            'password.current_password' => 'The password is not right.',
        ]);

        // Saves the same password under a new hash: with AuthenticateSession every other session fails its hash check.
        Auth::logoutOtherDevices(Input::text($request->input('password')));

        $request->session()->regenerate();
        app(EndSessions::class)->forUser($request->user(), except: $request->session()->getId());

        return redirect()->route('members.profile')->with('status', 'Your other sessions are signed out.');
    }

    /** The member's declaration to leave (statutes § 6): tells the people who manage members and stores the date. Deletes nothing yet; an admin ends the membership within one month. */
    public function requestEnd(Request $request): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Please check the box to confirm.']);

        return OneAtATime::run('end', (string) $request->user()->id, fn () => $this->endOnce($request->user()->refresh()));
    }

    private function endOnce(User $member): RedirectResponse
    {
        // An open request stays as it is: a repeat keeps the first date (the one-month clock) and sends nothing.
        if ($member->membership_end_requested_at !== null) {
            return redirect()->route('members.profile')->with('status', 'You have left ERN. The board confirms it by e-mail. Within one month your account is anonymized.');
        }

        $admins = User::whereNotNull('approved_at')
            ->whereHas('roles', fn ($query) => $query->where('role', Role::Admin->value))
            ->get();

        $sent = 0;
        foreach ($admins as $admin) {
            try {
                Mail::to($admin->email)->send(new MembershipEndRequested($member));
                $sent++;
            } catch (Throwable $e) {
                Log::warning('A request to end a membership could not be sent.', ['member' => $member->id, 'error' => $e::class]);
            }
        }

        if ($sent === 0) {
            return redirect()->route('members.profile')->with('status', 'Your request could not be sent, so you are still a member. Please try again later, or write to board@esportsresearch.net.');
        }

        // R9-25: from here on the member is not in the directory, so the link to the atlas goes in the same step. One query and not save(),
        // so that it can be tried again: the board already has the e-mail.
        $now = now();
        DB::transaction(fn () => DB::table('users')->where('id', $member->id)
            ->update(['membership_end_requested_at' => $now, 'updated_at' => $now, 'researcher_id' => null]), 3);
        $member->refresh();

        return redirect()->route('members.profile')->with('status', 'You have left ERN. The board confirms it by e-mail. Within one month your account is anonymized.');
    }

    /** Everything the platform stores about the member, as a JSON file. Built from a fixed list of fields. */
    public function download(Request $request): JsonResponse
    {
        $member = $request->user();
        $decision = MembershipDecision::where('member_id', $member->id)->where('decision', MembershipDecision::APPROVED)->latest('id')->first();
        $time = fn ($value) => $value?->toIso8601String();

        $data = [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'pending_email' => $member->pending_email,
            'page_address' => $member->slug,
            'institution' => $member->institution,
            'country' => $member->country,
            'city' => $member->city,
            'career_stage' => $member->career_stage,
            'research_interests' => $member->interests,
            'orcid' => $member->orcid,
            'discord_name' => $member->discord_name,
            'show_me_in_the_member_directory' => $member->listed_in_directory,
            'open_to_collaboration_requests' => $member->open_to_collaboration,
            'members_may_write_to_me' => $member->members_may_write,
            'show_my_discord_name_in_the_member_directory' => $member->show_discord_in_directory,
            // R8-18: the switch for the photo on About Us (it only matters while a board or volunteer entry is linked to the member).
            'show_my_photo_on_about_us' => (bool) $member->show_photo_on_about,
            // R8-17: the photo as it is stored, 400 by 400 pixels, without camera or location data.
            'photo' => ProfilePhoto::dataUri($member),
            'photo_updated_at' => $time($member->photo_updated_at),
            'saved_publications' => $member->savedPublications()->orderByPivot('created_at')->get()
                ->map(fn ($p) => ['slug' => $p->slug, 'title' => $p->title, 'saved_at' => $time($p->pivot->created_at ? Carbon::parse($p->pivot->created_at) : null)])->values()->all(),
            'saved_searches' => $member->savedSearches()->orderBy('created_at')->orderBy('id')->get()
                ->map(fn ($s) => ['label' => $s->toQuery()->label(), 'params' => $s->toQuery()->toParams(), 'saved_at' => $time($s->created_at), 'emails' => $s->frequencyLabel(), 'emails_checked_at' => $time($s->digest_checked_at)])->values()->all(),
            // R6-07 (decided by Tobi, 20 December 2026): the days on which a saved-search e-mail was sent to the member, from the stop links
            // (kept up to 180 days). Dates only, in UTC, each day once. Never a link, a token, a number or a search.
            'saved_search_emails_sent_on' => DB::table('digest_stop_links')->where('user_id', $member->id)->orderBy('created_at')->pluck('created_at')
                ->map(fn ($at) => Carbon::parse($at, 'UTC')->format('Y-m-d'))->unique()->values()->all(),
            // R4-14: the talks in the member's conference agenda. Never an id, never the room.
            'conference_agenda' => MemberAgenda::forDownload($member),
            'lecture_proposals' => $this->proposalsForDownload($member, $time),
            // R5-16: the member's own abstract submissions (as typed, drafts included, sent decisions with their feedback) and the reviews
            // the member wrote. Never an id, a reviewer, an unsent decision or who decided.
            'submissions' => MemberSubmissions::forDownload($member),
            'reviews_written' => MemberSubmissions::reviewsForDownload($member),
            // R4-35: the member's author claims. Never an id, never who decided.
            'abstract_claims' => AuthorClaims::forMember($member)->sortBy('id')->map(fn ($claim) => [
                'conference' => $claim->conferenceAbstract?->conference?->name,
                'abstract_title' => $claim->conferenceAbstract?->title,
                'author_as_listed' => $claim->author_name,
                'note' => $claim->note,
                'status' => $claim->statusLabel(),
                'refusal_reason' => $claim->refusal_reason,
                'claimed_at' => $time($claim->created_at),
                'decided_at' => $time($claim->decided_at),
            ])->values()->all(),
            // R9-25: the person of the atlas the member is linked to. Never an id, a state or an ORCID of that person.
            'atlas_person' => ($person = AtlasLink::personOf($member)) === null ? null : ['name' => $person->name, 'page' => $person->slug],
            'kind_of_membership' => MembershipKind::labelOf($member->membership_kind),
            'honorary_member' => (bool) $member->honorary,
            'assembly_invitations_by_post' => (bool) $member->invite_by_post,
            'assembly_invitations_by_post_since' => $time($member->invite_by_post_at),
            // R8-10: the assemblies the member was on the list of. Whether an admin added the member is a yes or no, never the admin's id.
            'assemblies_attended' => AssemblyAttendance::query()->with('assembly')->where('user_id', $member->id)->orderBy('checked_in_at')->orderBy('id')->get()
                ->map(fn ($row) => [
                    'assembly' => $row->assembly?->title,
                    'date' => $row->assembly?->localStart()->format('Y-m-d'),
                    'checked_in_at' => $time($row->checked_in_at),
                    'left_at' => $time($row->left_at),
                    'added_by_an_admin' => $row->added_by !== null,
                ])->values()->all(),
            // R1-59: the entries on About Us that are linked to the account.
            'about_us_entries' => TeamMember::query()->where('user_id', $member->id)->orderBy('id')->get()->map(fn (TeamMember $entry) => [
                'group' => TeamMember::GROUPS[$entry->group] ?? $entry->group,
                'name' => $entry->name,
                'affiliation' => $entry->affiliation,
                'role' => $entry->role_title,
                'in_office_from' => $entry->term_from?->toDateString(),
                'in_office_until' => $entry->term_until?->toDateString(),
            ])->values()->all(),
            // R1-59: sign-ins of accounts with a role beyond member, kept 90 days. The times only, never the network value.
            'sign_ins_with_a_team_role' => TeamSignIn::query()->where('member_id', $member->id)->orderBy('id')->get(['id', 'created_at'])
                ->map(fn (TeamSignIn $row) => $time($row->created_at))->values()->all(),
            // R1-49: the member's own role history, as long as the log keeps it (2 years). Never who changed it.
            'role_history' => MemberAdminLog::query()->where('member_id', $member->id)
                ->whereIn('action', [MemberAdminLog::ROLE_GIVEN, MemberAdminLog::ROLE_REMOVED, MemberAdminLog::ADMIN_CREATED])->orderBy('id')->get(['id', 'action', 'role', 'created_at'])
                ->map(fn (MemberAdminLog $row) => [
                    'role' => Role::tryFrom((string) $row->role)?->label(),
                    'change' => $row->action === MemberAdminLog::ROLE_REMOVED ? 'removed' : 'given',
                    'at' => $time($row->created_at),
                ])->values()->all(),
            'roles' => $member->roles->map(fn ($role) => $role->role->label())->values()->all(),
            'member_since' => $time($member->approved_at),
            'imported_from_old_member_list_at' => $time($member->imported_at),
            'invitation_sent_at' => $time($member->invited_at),
            'email_confirmed_at' => $time($member->email_verified_at),
            'account_created_at' => $time($member->created_at),
            'last_changed_at' => $time($member->updated_at),
            'membership_end_requested_at' => $time($member->membership_end_requested_at),
            'two_factor_sign_in_on_since' => $time($member->two_factor_confirmed_at),
            'application' => $decision ? [
                'applied_on' => $decision->applied_at?->toDateString(),
                'agreed_to_code_of_conduct_and_privacy_policy_at' => $time($decision->agreed_at),
            ] : null,
        ];

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="ern-my-data-'.now()->toDateString().'.json"',
            'Cache-Control' => 'no-store, private',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The member's own lecture proposals (R3-16), found through the account only (never through the e-mail address) and
     * built from a fixed list of fields. Never: ids, the token, the lecture team's internal notes, the owner, who wrote a
     * feedback, the source, the slides path or file, other people's proposals.
     *
     * @return list<array<string, mixed>>
     */
    private function proposalsForDownload(User $member, callable $time): array
    {
        return $member->lectureProposals()->with(['series', 'feedback', 'seriesLecture.series'])
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (LectureProposal $p) => [
                'sent_at' => $time($p->created_at),
                'series' => $p->series !== null ? 'Autumn '.$p->series->year : null,
                'status' => ProposalStatus::label($p),
                'status_changed_at' => $time($p->outcome_at),
                'lecture_date' => $time($p->seriesLecture?->starts_at),
                'title' => $p->title,
                'short_description' => $p->description,
                'intended_students' => $p->level,
                'format_and_length' => $p->format,
                'what_students_can_do_afterwards' => $p->outcomes,
                'name' => $p->name,
                'agreed_to_publish_at' => $time($p->publish_agreed_at),
                'email' => $p->email,
                'your_expertise' => $p->expertise,
                'availability_in_autumn' => $p->availability,
                'your_time_zone' => $p->timezone_note,
                'materials_you_offer' => $p->materials_offer,
                'support_you_wish' => $p->support_wish,
                'permissions' => [
                    'recording_allowed' => (bool) $p->perm_recording,
                    'sharing_slides_allowed' => (bool) $p->perm_slides_share,
                    'adapting_slides_allowed' => (bool) $p->perm_slides_adapt,
                    'given_at' => $time($p->permissions_at),
                    'text_version' => $p->permissions_text_version,
                    'withdrawn_at' => $time($p->permission_withdrawn_at),
                ],
                'materials' => [
                    'reading_list' => $p->mat_reading,
                    'two_questions_to_prepare' => $p->mat_questions,
                    'idea_for_the_activity' => $p->mat_activity,
                    'slides_uploaded_at' => $time($p->slides_uploaded_at),
                    'reading_list_saved_at' => $time($p->mat_reading_at),
                    'two_questions_saved_at' => $time($p->mat_questions_at),
                    'idea_for_the_activity_saved_at' => $time($p->mat_activity_at),
                    'sent_for_review_at' => $time($p->materials_sent_at),
                    'accepted_at' => $time($p->materials_accepted_at),
                ],
                'last_changed_at' => $time($p->updated_at),
                'feedback' => $p->feedback->map(fn ($f) => ['date' => $time($f->created_at), 'text' => $f->body])->values()->all(),
            ])->values()->all();
    }
}
