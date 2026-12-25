<?php

namespace App\Members;

use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\ContentLog;
use App\Models\LectureProposal;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Anonymizes one member (R1-31; R1-32 runs it again after a restore). The row stays, so that ids in logs
 * stay valid. Idempotent, and it does not care whether the row is still approved: a restored row has
 * its roles, sessions and saved items back. It writes no member log line (the caller does); About Us changes write their content log lines here.
 *
 * Two lists keep this honest. Every column of `users` is named in CLEARED_COLUMNS or REPLACED_COLUMNS,
 * and every foreign key to `users` is named in REFERENCES. A test fails when a new column or key is in neither.
 */
final class AnonymizeMember
{
    /** Emptied: the profile, contact and security fields. */
    public const CLEARED_COLUMNS = [
        'first_name', 'last_name', 'email_verified_at', 'institution', 'country', 'city', 'career_stage',
        'interests', 'orcid', 'discord_name', 'listed_in_directory', 'open_to_collaboration', 'members_may_write',
        'show_discord_in_directory', 'pending_email', 'pending_email_requested_at',
        'membership_end_requested_at', 'two_factor_secret', 'two_factor_recovery_codes',
        'two_factor_confirmed_at', 'approved_at', 'imported_at', 'invited_at', 'membership_kind', 'honorary',
        'invite_by_post', 'invite_by_post_at', 'photo_path', 'photo_updated_at', 'show_photo_on_about',
        // R9-25: which person of the atlas the member is. The person stays: it comes from published works, not from the account.
        'researcher_id',
    ];

    /** Kept as they are, or set to a new value that holds nothing about the person. */
    public const REPLACED_COLUMNS = [
        'id', 'created_at', 'updated_at', 'membership_ended_at', 'password', 'remember_token', 'slug', 'email',
    ];

    /** Every reference to `users` from another table, and what happens to it. */
    public const REFERENCES = [
        'user_roles.user_id' => 'delete',
        'saved_publications.user_id' => 'delete',
        'saved_searches.user_id' => 'delete',
        // R6-07: the stop links of the saved-search e-mails (that and when an e-mail went to the member) go at once; also after a restore.
        'digest_stop_links.user_id' => 'delete',
        // R5-43: a conflict of interest declared as the final editor or as a reviewer (R5-45). The mark on the submission stays.
        'submission_editor_conflicts.user_id' => 'delete',
        'member_admin_log.actor_id' => 'keep',
        'member_admin_log.member_id' => 'keep',
        'membership_decisions.decided_by' => 'keep',
        'membership_decisions.member_id' => 'keep',
        'database_log.actor_id' => 'keep',
        'publication_reports.closed_by' => 'keep',
        'publication_candidates.decided_by' => 'keep',
        // R9-03: who reviewed an entry stays as an id (team work); no page shows it.
        'publications.reviewed_by' => 'keep',
        'restore_role_differences.member_id' => 'keep',
        'content_log.actor_id' => 'keep',
        'team_sign_ins.member_id' => 'keep',
        'teaching_units.draft_saved_by' => 'keep',
        'teaching_log.actor_id' => 'keep',
        // R3-26, decided by Tobi on 8 December 2026: a proposal stays (its own copy of name and address follows the
        // proposal periods) but is unlinked from the account. The speaker keeps the private link.
        'lecture_proposals.user_id' => 'unlink',
        'lecture_proposals.owner_id' => 'keep',
        'proposal_feedback.sent_by' => 'keep',
        'assemblies.created_by' => 'keep',
        // R6-02: the editor who added a press source stays as an id (team work). The row is deleted when an editor removes the source.
        'press_sources.created_by' => 'keep',
        // R6-03: the editor who checked a press headline stays as an id (team work, like publication_candidates.decided_by). Set by R6-04.
        'press_items.decided_by' => 'keep',
        // R8-05: the writer and the sender of an e-mail to all members stay (ids only); a member an e-mail could not
        // be sent to is deleted from the list of failures, with the member's other personal data.
        'member_mailings.created_by' => 'keep',
        'member_mailings.sent_by' => 'keep',
        'member_mailing_failures.user_id' => 'delete',
        // R8-10: the attendance list is part of the minutes. The link to the account is emptied, the name and the kind stay
        // (decided by Tobi on 9 December 2026). The admin who added a member stays as an id.
        'assembly_attendance.user_id' => 'unlink',
        'assembly_attendance.added_by' => 'keep',
        // R8-15: the admin who removed a member from the list stays as an id.
        'assembly_attendance.removed_by' => 'keep',
        // R8-11: the person a vote is about and a candidate are unlinked from the account; the wording and the candidate's name
        // stay (statutes § 15 (6)). The admins who opened, closed, confirmed or applied a vote stay as ids. The exclusion and the
        // voter row stay on purpose and go with the confirmation: deleting a voter row during an open vote would make voters and
        // ballots differ and block the closing. A member whose membership ended cannot vote again (`mayVote()`).
        'assembly_votes.subject_user_id' => 'unlink',
        'assembly_votes.opened_by' => 'keep',
        'assembly_votes.closed_by' => 'keep',
        'assembly_votes.confirmed_by' => 'keep',
        'assembly_votes.applied_by' => 'keep',
        'assembly_candidates.user_id' => 'unlink',
        'assembly_vote_exclusions.user_id' => 'keep',
        'assembly_voters.user_id' => 'keep',
        // R8-18: a board entry is unlinked. It keeps the member's current name as text, loses the institution, and shows no photo.
        // R8-33 (decided by Tobi on 12 December 2026): a volunteer entry (group governance) is deleted, with one content log line
        // `deleted` and no actor. The column itself is never kept pointing at the account.
        'team_members.user_id' => 'unlink',
        // R8-33 (found by the R8-22 review): the member a paused mailing counted refusals for. No foreign key. Emptied with its count.
        'member_mailings.refused_user_id' => 'unlink',
        // R4-09 (decided by Tobi on 12 December 2026): who changed the presenters' agreement of an abstract. The history row stays
        // (it is the record of the agreement); the link to the account is emptied.
        'conference_abstract_agreements.changed_by' => 'unlink',
        // R4-35: the member's author claims (the note is personal data) and with them every link on an abstract page and the
        // "Abstracts and talks" of the researcher page. Deleted; also after a restore.
        'conference_abstract_claims.user_id' => 'delete',
        // R4-14: the talks a member plans to attend say where a person will be. Deleted; also after a restore.
        'conference_agenda_items.user_id' => 'delete',
        // R5-02: a submission stays with its own copy of name and address and its private link until its normal deletion (R5-18);
        // only the link to the account is emptied.
        'submissions.user_id' => 'unlink',
        // R5-08: a review stays with its submission. The link to the reviewer is emptied: an open row becomes a free place, a
        // finished one shows as "Reviewer <n>". The team member who asked the reviewer stays as an id.
        'submission_reviews.reviewer_id' => 'unlink',
        'submission_reviews.assigned_by' => 'keep',
        // R5-10: the final editor who saved a decision stays as an id (shown in the admin area only).
        'submission_decisions.decided_by' => 'keep',
        // R5-11: the person who pressed "Send all saved decisions" stays as an id (the actor of the job's log line).
        'submission_decisions.send_requested_by' => 'keep',
    ];

    /** Columns in REFERENCES that hold a member id without a foreign key. The test checks that they exist and have no key. */
    public const WITHOUT_FOREIGN_KEY = ['member_mailings.refused_user_id'];

    public function __construct(private readonly EndSessions $sessions) {}

    public function __invoke(User $member, CarbonInterface $endedAt): void
    {
        DB::transaction(function () use ($member, $endedAt) {
            // The reset links are keyed by the address, so they go before the address does.
            Password::broker()->deleteToken($member);
            $this->sessions->forUser($member);

            // The photo file goes after the commit (R8-17). The path is read inside the transaction, from the row itself and
            // with the row locked, so an upload at the same moment either finishes first (and is seen here) or waits and is refused.
            // The whole row is loaded under the lock and the model is refreshed from it, so a photo saved after the caller
            // loaded the member is seen as a change when the columns are cleared below.
            $locked = User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            $photoPath = $locked->photo_path;
            $member->setRawAttributes($locked->getAttributes(), true);
            DB::afterCommit(fn () => ProfilePhoto::deleteFile(is_string($photoPath) ? $photoPath : null));

            $member->roles()->delete();
            $member->savedPublications()->detach();
            $member->savedSearches()->delete();
            DB::table('digest_stop_links')->where('user_id', $member->id)->delete();
            MemberMailingFailure::query()->where('user_id', $member->id)->delete();
            // The count belongs to this member: both go, the mailing and its cursor stay. toBase: updated_at is not touched.
            MemberMailing::query()->toBase()->where('refused_user_id', $member->id)->update(['refused_user_id' => null, 'refused_runs' => 0]);
            AssemblyAttendance::query()->where('user_id', $member->id)->update(['user_id' => null]);
            AssemblyVote::query()->toBase()->where('subject_user_id', $member->id)->update(['subject_user_id' => null]);
            AssemblyCandidate::query()->where('user_id', $member->id)->update(['user_id' => null]);
            DB::table('conference_abstract_claims')->where('user_id', $member->id)->delete();
            DB::table('conference_agenda_items')->where('user_id', $member->id)->delete();
            DB::table('conference_abstract_agreements')->where('changed_by', $member->id)->update(['changed_by' => null]);
            // toBase: updated_at is not touched.
            Submission::query()->toBase()->where('user_id', $member->id)->update(['user_id' => null]);
            DB::table('submission_editor_conflicts')->where('user_id', $member->id)->delete();
            // R5-08: an open review becomes a free place, a finished one stays as "Reviewer <n>". toBase: updated_at is not touched.
            SubmissionReview::query()->toBase()->where('reviewer_id', $member->id)->update(['reviewer_id' => null]);
            // No step or outcome changes, so the deletion clock of the proposal does not restart.
            LectureProposal::query()->where('user_id', $member->id)->update(['user_id' => null]);

            // R8-18: before the name columns are cleared, so that the entry keeps the name as it is now. The institution is not kept.
            $this->unlinkAboutUs($member, $endedAt);

            $cleared = array_fill_keys(self::CLEARED_COLUMNS, null);
            foreach (['listed_in_directory', 'open_to_collaboration', 'members_may_write', 'show_discord_in_directory', 'honorary', 'invite_by_post', 'show_photo_on_about'] as $flag) {
                $cleared[$flag] = false;
            }
            $cleared['first_name'] = '';
            $cleared['last_name'] = '';

            // A new hash of a random string that is never stored: nobody knows this password, and every
            // session that is still running fails its hash check. Not null, because the framework skips
            // users with an empty password.
            $member->forceFill($cleared + [
                'slug' => 'ended-'.$member->id,
                'email' => 'ended-'.$member->id.'@members.invalid',
                'password' => Hash::make(Str::random(64)),
                'membership_ended_at' => $endedAt,
            ])->save();
            $member->unsetRelation('roles');
        });
    }

    /**
     * A volunteer entry (group governance) linked to the member is deleted, with one `deleted` line in the content log: no actor, the
     * entry id only (R8-33, decided by Tobi on 12 December 2026). Every other linked entry (a board entry) gets the member's current
     * full name as text, loses the institution and the link (R8-18, decided by Tobi on 9 December 2026), and one `unlinked` line in
     * the content log with no actor. An open term ends on
     * the day the membership ends (statutes § 9 (2), R8-19): the date in the event time zone; an earlier end stays. Nothing to do on
     * a second run (after a restore): the entries are not linked any more, and the name is already empty.
     */
    private function unlinkAboutUs(User $member, CarbonInterface $endedAt): void
    {
        $day = $endedAt->copy()->setTimezone(config('ern.event_timezone'))->toDateString();
        $entries = TeamMember::query()->where('user_id', $member->id)->lockForUpdate()->get();
        foreach ($entries as $entry) {
            // R8-33 (decided by Tobi on 12 December 2026): a volunteer entry goes from About Us. Board entries are unlinked below
            // and keep name and years under "Former ERN Board Members".
            if ($entry->group === 'governance') {
                $id = $entry->id;
                $entry->delete();
                ContentLog::write(ContentLog::KIND_PERSON, ContentLog::DELETED, null, $id);

                continue;
            }
            $update = ['user_id' => null, 'affiliation' => null];
            if ($entry->group === 'board' && ($entry->term_until === null || $entry->term_until->toDateString() > $day)) {
                $update['term_until'] = $day;
            }
            if (trim($member->full_name) !== '') {
                $update['name'] = Str::limit($member->full_name, 120, '');
            }
            $entry->forceFill($update)->save();
            ContentLog::write(ContentLog::KIND_PERSON, ContentLog::UNLINKED, null, $entry->id);
        }
    }
}
