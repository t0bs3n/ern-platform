<?php

namespace App\Http\Controllers\Admin;

use App\Assembly\ApplyMakeOrdinary;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateMembershipKindRequest;
use App\Http\Requests\Admin\UpdateRolesRequest;
use App\Mail\ApplicationDeclined;
use App\Mail\WelcomeMember;
use App\Members\ApproveApplication;
use App\Members\AtlasLink;
use App\Members\ChangeRoles;
use App\Members\DecisionException;
use App\Members\DeclineApplication;
use App\Members\EndMembership;
use App\Members\InviteByPost;
use App\Members\MailingRecipients;
use App\Members\MemberListCsv;
use App\Members\MembershipKind;
use App\Members\MissedInvitations;
use App\Members\SetMembershipKind;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailingFailure;
use App\Models\MembershipApplication;
use App\Models\MembershipDecision;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\Input;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** The Members tab (R1-10): open applications, approve or decline. Routes carry can:manage-members. */
class MembersAdminController extends Controller
{
    public function index(Request $request): View
    {
        $q = Str::limit(trim(Input::text($request->query('q'))), 100, '');
        $members = User::whereNotNull('approved_at')->with('roles');
        // R8-01: the only filter value is "not-set"; any other value is ignored.
        $kindNotSet = $request->query('kind') === 'not-set';
        if ($kindNotSet) {
            $members->whereNull('membership_kind');
        }
        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = Like::contains($word);
            $members->where(function ($query) use ($like) {
                foreach (['first_name', 'last_name', 'country', 'institution'] as $column) {
                    $query->orWhereRaw($column." LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $since = now()->subDays(MembershipApplication::KEEP_DECLINED_DAYS);

        return view('admin.members.index', [
            'open' => MembershipApplication::where('status', MembershipApplication::OPEN)->latest()->get(),
            'declined' => MembershipApplication::where('status', MembershipApplication::DECLINED)->where('decided_at', '>=', $since)->latest('decided_at')->get(),
            'q' => $q,
            'kindNotSet' => $kindNotSet,
            'members' => $members->orderBy('last_name')->orderBy('first_name')->orderBy('id')->paginate(50)->withQueryString(),
            'memberTotal' => User::whereNotNull('approved_at')->count(),
            'byPostCount' => $this->byPostQuery()->count(),
            'approved' => MembershipDecision::with('member')->where('decision', MembershipDecision::APPROVED)->where('created_at', '>=', $since)->latest()->get(),
        ]);
    }

    /** Current members who excluded e-mail for assembly invitations (R8-04). The rule of who is a current member is in MailingRecipients (R8-08): members who sent "End my membership" are not listed. */
    private function byPostQuery(): Builder
    {
        return (new MailingRecipients)->byPost();
    }

    /** "Invite in writing" (R8-04): the members who get no invitation e-mail. No address is shown and there is no paging, so that nobody is missed. Routes carry can:manage-members. */
    public function byPost(): View
    {
        $named = fn (Builder $query) => $query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get();

        // Per assembly whose invitation went out (R8-08): names only, never an address.
        $assemblies = Assembly::query()->whereIn('status', [Assembly::INVITED, Assembly::OPEN])->whereNotNull('invitation_mailing_id')
            ->with('invitationMailing')->orderByDesc('starts_at')->orderByDesc('id')->get()
            ->filter(fn (Assembly $assembly) => $assembly->invitationMailing !== null)
            ->map(function (Assembly $assembly) use ($named): array {
                $mailing = $assembly->invitationMailing;
                $listed = fn (string $reason) => $named(User::query()->whereIn('id', MemberMailingFailure::query()
                    ->where('mailing_id', $mailing->id)->where('reason', $reason)->select('user_id')));

                return [
                    'assembly' => $assembly,
                    'mailing' => $mailing,
                    'byPost' => $listed(MemberMailingFailure::BY_POST),
                    'unusable' => $listed(MemberMailingFailure::UNUSABLE),
                    // Their request to end the membership was open when the e-mails went out, and was withdrawn (R8-39).
                    'missed' => $listed(MemberMailingFailure::MISSED),
                    // Members approved after the last e-mail went out never got the invitation.
                    'joined' => $mailing->finished_at === null ? collect() : $named((new MailingRecipients)->joinedAfter($mailing)),
                ];
            });

        return view('admin.members.by-post', [
            'members' => $named($this->byPostQuery()),
            'assemblies' => $assemblies,
        ]);
    }

    public function approve(Request $request, MembershipApplication $application, ApproveApplication $approve): RedirectResponse
    {
        // R8-01: the kind comes first. Without a valid choice nothing is created and nothing is sent.
        $kind = is_string($request->input('kind')) ? MembershipKind::tryFrom($request->input('kind')) : null;
        if ($kind === null) {
            return back()->withErrors(['kind_'.$application->id => 'Choose the kind of membership.']);
        }

        try {
            $member = $approve($application, $request->user(), $kind);
        } catch (DecisionException $e) {
            return back()->with('status', $e->getMessage());
        }

        try {
            Mail::to($member->email)->send(new WelcomeMember($member));
            $this->markSent(['member_id' => $member->id, 'decision' => MembershipDecision::APPROVED]);
        } catch (Throwable $e) {
            Log::warning('The welcome e-mail could not be sent.', ['member' => $member->id, 'error' => $e::class]);

            return back()->with('status', 'Approved. The welcome e-mail could not be sent. Write to the new member yourself and tell them to use "Forgot your password?" on the sign-in page.');
        }

        return back()->with('status', 'Approved, welcome e-mail sent');
    }

    public function decline(Request $request, MembershipApplication $application, DeclineApplication $decline): RedirectResponse
    {
        try {
            $application = $decline($application, $request->user());
        } catch (DecisionException $e) {
            return back()->with('status', $e->getMessage());
        }

        try {
            Mail::to($application->email)->send(new ApplicationDeclined($application));
            $this->markSent(['application_id' => $application->id, 'decision' => MembershipDecision::DECLINED]);
        } catch (Throwable $e) {
            Log::warning('The answer to a declined application could not be sent.', ['application' => $application->id, 'error' => $e::class]);

            return back()->with('status', 'Declined. The e-mail to the applicant could not be sent.');
        }

        return back()->with('status', 'Declined.');
    }

    /**
     * Deletes an open application without an e-mail (R1-72). The confirmation e-mail promises this to people whose address
     * somebody else typed. The log line holds the number of the application only. Backups keep the application for their time.
     */
    public function destroyApplication(Request $request, MembershipApplication $application): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($request, $application): bool {
            $row = MembershipApplication::whereKey($application->id)->lockForUpdate()->first();
            if ($row === null || $row->status !== MembershipApplication::OPEN) {
                return false;
            }
            $row->delete();
            MemberAdminLog::write(MemberAdminLog::APPLICATION_DELETED, $request->user()->id, detail: 'application:'.$row->id);

            return true;
        });

        return redirect()->route('admin.members.index')->with('status', $deleted ? 'Application deleted. No e-mail was sent.' : 'This application was already decided.');
    }

    /** Notes on the decision that the e-mail to the applicant went out. */
    private function markSent(array $where): void
    {
        MembershipDecision::where($where)->latest('id')->first()?->forceFill(['email_sent_at' => now()])->save();
    }

    /** One member, with the rights box. Unapproved or unknown members answer 404. */
    public function show(User $member): View
    {
        abort_unless($member->isApproved(), 404);

        // R8-18: the warning matches on the account link only, never on the name. Extraordinary or not set: the office ends with
        // the ordinary membership (statutes § 9 (2)). Nothing changes by itself.
        $onBoard = $member->membership_kind !== MembershipKind::Ordinary && TeamMember::boardEntryOf($member);

        return view('admin.members.show', ['member' => $member->load('roles'), 'onBoard' => $onBoard, 'ordinarySince' => ApplyMakeOrdinary::since($member), 'atlasPerson' => AtlasLink::personOf($member)]);
    }

    /** An admin sets the kind of membership and the honorary mark (R8-01). Gate and fresh password check are on the route. */
    public function updateKind(UpdateMembershipKindRequest $request, User $member, SetMembershipKind $set): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        $set($request->user(), $member, $request->kind(), $request->honorary(), $request);

        return redirect()->route('admin.members.show', $member)->with('status', 'Kind of membership saved.');
    }

    /** An admin sets the switch for assembly invitations by post (R8-04). Gate and fresh password check are on the route. */
    public function updateByPost(Request $request, User $member, InviteByPost $byPost): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        $byPost($request->user(), $member, $request->boolean('invite_by_post'));

        return redirect()->route('admin.members.show', $member)->with('status', 'Invitation choice saved.');
    }

    public function updateRoles(UpdateRolesRequest $request, User $member, ChangeRoles $change): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        // The form always says which roles it showed: every member has at least one. Without them it is an old or a broken page.
        $shown = $request->shown();
        if ($shown === null) {
            return redirect()->route('admin.members.show', $member)->withErrors(['roles' => ChangeRoles::CHANGED]);
        }

        try {
            $result = $change($request->user(), $member, $request->roles(), $shown);
        } catch (DecisionException $e) {
            return redirect()->route('admin.members.show', $member)->withErrors(['roles' => $e->getMessage()]);
        }

        $labels = $member->fresh('roles')->roles->sortBy(fn ($r) => array_search($r->role, Role::cases(), true))->map(fn ($r) => $r->role->label())->implode(', ');
        $message = 'Rights saved for '.$member->full_name.': '.$labels.'.';
        if ($result['movedFrom'] !== null) {
            $message .= ' Final editor was taken from '.$result['movedFrom']->full_name.', because one person holds this role.';
        }

        return redirect()->route('admin.members.show', $member)->with('status', $message);
    }

    /** An admin removes another member's two-factor sign-in (R1-29). Fresh password check; logged without any secret. */
    public function removeTwoFactor(Request $request, User $member, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        $back = redirect()->route('admin.members.show', $member);

        if ($member->is($request->user())) {
            return $back->with('status', 'Change your own two-factor sign-in under My details.');
        }
        if ($member->two_factor_secret === null) {
            return $back->with('status', $member->full_name.' has no two-factor sign-in.');
        }

        DB::transaction(function () use ($disable, $member, $request) {
            $disable($member);
            MemberAdminLog::write(MemberAdminLog::TWO_FACTOR_REMOVED, $request->user()->id, $member->id);
        });

        return $back->with('status', 'Two-factor sign-in removed for '.$member->full_name.'.');
    }

    /** The page that asks "End this membership?" (R1-31). Gate and fresh password check are on the route. */
    public function confirmEnd(User $member): View
    {
        abort_unless($member->isApproved(), 404);

        return view('admin.members.end', ['member' => $member->load('roles')]);
    }

    /** Ends the membership: anonymized and signed out everywhere. Never names the member in the answer. */
    public function end(Request $request, User $member, EndMembership $end): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        try {
            $end($request->user(), $member);
        } catch (DecisionException $e) {
            return redirect()->route('admin.members.show', $member)->withErrors(['end' => $e->getMessage()]);
        }

        return redirect()->route('admin.members.index')->with('status', 'The membership has ended. The account is anonymized and signed out everywhere.');
    }

    /** An admin removes a wrong "This is me" (R9-35). Gate on the route. The member can link again. */
    public function removeAtlasLink(Request $request, User $member): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        $removed = DB::transaction(function () use ($request, $member): bool {
            $removed = AtlasLink::remove($member->id);
            if ($removed) {
                MemberAdminLog::write(MemberAdminLog::ATLAS_LINK_REMOVED, $request->user()->id, $member->id);
            }

            return $removed;
        });

        return redirect()->route('admin.members.show', $member)->with('status', $removed ? 'The link to the atlas is removed.' : 'There is no link to the atlas.');
    }

    /** Clears a request to end the membership without ending it (the request was sent by mistake and the member withdrew it). Logged. */
    public function closeEndRequest(Request $request, User $member): RedirectResponse
    {
        abort_unless($member->isApproved(), 404);

        $back = redirect()->route('admin.members.show', $member);

        $missed = 0;
        $closed = DB::transaction(function () use ($member, $request, &$missed) {
            $missed = 0;
            $invitations = MissedInvitations::lock();
            $locked = User::whereKey($member->id)->lockForUpdate()->first();
            if ($locked === null || ! $locked->isApproved() || $locked->membership_end_requested_at === null) {
                return false;
            }
            $requestedAt = $locked->membership_end_requested_at;
            $locked->forceFill(['membership_end_requested_at' => null])->save();
            $missed = MissedInvitations::record($locked, $requestedAt, $invitations);
            MemberAdminLog::write(MemberAdminLog::END_REQUEST_CLOSED, $request->user()->id, $member->id);

            return true;
        }, attempts: 3); // ending the same membership locks the two rows the other way round

        if (! $closed) {
            return $back->with('status', 'There is no open request.');
        }

        return $back->with('status', 'The request is marked as handled. The membership continues.'
            .($missed > 0 ? ' An invitation to a General Assembly went out in the meantime without this member. Invite them by letter: Members, "Invite in writing".' : ''));
    }

    /** The member list as a CSV file. Logged. */
    public function export(Request $request, MemberListCsv $csv): StreamedResponse
    {
        MemberAdminLog::write(MemberAdminLog::LIST_EXPORTED, $request->user()->id, null, null, 'rows:'.$csv->count());

        return $csv->download();
    }
}
