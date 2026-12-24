<?php

namespace App\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\TeamSignIn;
use Illuminate\Database\Eloquent\Model;

/**
 * The plain-language text of a log line (R1-39). No database access. The text may hold two slots,
 * `{member}` and `{entry}`, which the view fills with escaped output (a name or a link).
 * An action word that is not known shows as it is, never an error.
 */
final class LogLines
{
    public static function describe(string $log, Model $row): string
    {
        return match (true) {
            $row instanceof MemberAdminLog => self::member($row),
            $row instanceof DatabaseLog => self::database($row),
            $row instanceof ContentLog => self::content($row),
            $row instanceof TeamSignIn => 'Signed in',
            default => '',
        };
    }

    /** The extra words of a line, if the log keeps any: only ids and words, shown muted. */
    public static function detail(Model $row): ?string
    {
        $detail = $row->detail ?? null;
        if (! is_string($detail) || $detail === '') {
            return null;
        }
        if ($row instanceof DatabaseLog && $row->action === DatabaseLog::MERGED && preg_match('/^into entry (\d+)$/', $detail, $m)) {
            return '(into entry '.$m[1].')';
        }
        if ($row instanceof DatabaseLog && self::undoneReview($row)) {
            return null;
        }
        if ($row instanceof MemberAdminLog && preg_match('/^rows:(\d+)$/', $detail, $m)) {
            return '('.$m[1].' '.((int) $m[1] === 1 ? 'row' : 'rows').')';
        }

        if ($row instanceof MemberAdminLog && preg_match('/^ordinary vote:(\d+)$/', $detail, $m)) {
            return '(by a vote of a General Assembly, vote '.$m[1].')';
        }

        return $detail;
    }

    private static function member(MemberAdminLog $row): string
    {
        $role = Role::tryFrom((string) $row->role)?->label() ?? (string) $row->role;

        return match ($row->action) {
            MemberAdminLog::ROLE_GIVEN => 'Gave the role '.$role.' to {member}',
            MemberAdminLog::ROLE_REMOVED => 'Removed the role '.$role.' from {member}',
            MemberAdminLog::LIST_EXPORTED => 'Exported the member list',
            MemberAdminLog::TWO_FACTOR_REMOVED => 'Removed the two-factor sign-in of {member}',
            MemberAdminLog::TWO_FACTOR_RESET => 'Reset the two-factor sign-in from the server for {member}',
            MemberAdminLog::MEMBERSHIP_ENDED => 'Ended the membership of {member}',
            MemberAdminLog::ATLAS_LINK_REMOVED => 'Removed the link of {member} to a page in the atlas',
            MemberAdminLog::END_REQUEST_CLOSED => 'Marked the request of {member} to end the membership as handled',
            MemberAdminLog::APPLICATION_DELETED => 'Deleted an application without an e-mail',
            MemberAdminLog::MEMBERSHIP_ENDED_AGAIN => 'Ended the membership of {member} again after a restore',
            MemberAdminLog::ADMIN_CREATED => 'Created the first admin: {member}',
            MemberAdminLog::MEMBERS_IMPORTED => 'Imported members from the old member list',
            MemberAdminLog::INVITATIONS_SENT => 'Sent invitations to imported members',
            MemberAdminLog::KIND_SET => 'Set the kind of membership of {member}',
            MemberAdminLog::HONORARY_SET => 'Marked {member} as an honorary member',
            MemberAdminLog::HONORARY_REMOVED => 'Removed the honorary mark of {member}',
            MemberAdminLog::KINDS_IMPORTED => "Set kinds of membership from the board's list",
            MemberAdminLog::BY_POST_ON => 'Switched on assembly invitations by post for {member}',
            MemberAdminLog::BY_POST_OFF => 'Switched off assembly invitations by post for {member}',
            MemberAdminLog::ASSEMBLY_CREATED => 'Prepared a General Assembly',
            MemberAdminLog::ASSEMBLY_CANCELED => 'Canceled a General Assembly',
            MemberAdminLog::MAILING_SENT => 'Sent an e-mail to all members',
            MemberAdminLog::ASSEMBLY_INVITED => 'Started the invitation to a General Assembly',
            MemberAdminLog::INVITATION_SENT => 'Finished sending the invitation to a General Assembly',
            MemberAdminLog::ASSEMBLY_OPENED => 'Started a General Assembly',
            MemberAdminLog::ASSEMBLY_ENDED => 'Ended a General Assembly',
            MemberAdminLog::ATTENDANCE_ADDED => 'Added {member} to the attendance list of a General Assembly',
            MemberAdminLog::ATTENDANCE_REMOVED => 'Removed {member} from the attendance list of a General Assembly',
            MemberAdminLog::MINUTES_UPLOADED => 'Uploaded the signed minutes of a General Assembly',
            MemberAdminLog::VOTE_OPENED => 'Opened a vote at a General Assembly',
            MemberAdminLog::VOTE_CLOSED => 'Closed a vote at a General Assembly',
            MemberAdminLog::VOTE_CANCELED => 'Canceled a vote at a General Assembly',
            MemberAdminLog::VOTE_CONFIRMED => 'Confirmed a vote result at a General Assembly',
            MemberAdminLog::ACCEPTANCE_SET => 'Recorded that an elected candidate accepted',
            MemberAdminLog::ACCEPTANCE_REMOVED => 'Removed the acceptance of an elected candidate',
            MemberAdminLog::BOARD_UPDATED => 'Updated the board list from a General Assembly',
            MemberAdminLog::MAILING_CANCELED => 'Stopped sending an e-mail to all members',
            default => (string) $row->action,
        };
    }

    private static function undoneReview(DatabaseLog $row): bool
    {
        return $row->action === DatabaseLog::UNDONE && in_array($row->detail, [DatabaseLog::REVIEWED, DatabaseLog::REVIEW_OUT, DatabaseLog::REVIEW_UNCLEAR], true);
    }

    private static function database(DatabaseLog $row): string
    {
        return match ($row->action) {
            DatabaseLog::ADDED => 'Added {entry}',
            DatabaseLog::EDITED => 'Edited {entry}',
            DatabaseLog::HIDDEN => 'Hid {entry}',
            DatabaseLog::SHOWN => 'Showed {entry} again',
            DatabaseLog::REPORT_CLOSED => 'Closed a problem report on {entry}',
            DatabaseLog::LIST_CHANGED => 'Changed a reading list',
            DatabaseLog::PUBLISHED => 'Published {entry}',
            DatabaseLog::REJECTED => 'Rejected a candidate',
            DatabaseLog::UNDONE => self::undoneReview($row) ? 'Undid the decision on {entry}' : 'Undid a decision',
            DatabaseLog::REVIEWED => 'Decided that {entry} belongs',
            DatabaseLog::REVIEW_OUT => 'Decided that {entry} does not belong',
            DatabaseLog::REVIEW_UNCLEAR => 'Marked {entry} as unclear',
            DatabaseLog::PERSON_OBJECTED => 'Took a person out of the atlas',
            DatabaseLog::PERSON_SHOWN => 'Decided that a person is somebody else and shows them',
            DatabaseLog::PERSON_UNLINKED => 'Separated works from a person',
            DatabaseLog::PERSON_DELETED => 'Deleted the row of a person who was taken out',
            DatabaseLog::DUPLICATE => 'Marked a found article as already in the database: {entry}',
            DatabaseLog::MERGED => 'Merged {entry} into another entry',
            DatabaseLog::IMPORTED => 'Imported entries',
            DatabaseLog::COMPLETED => 'Completed entries with abstracts and keywords from the table',
            DatabaseLog::LITERATURE_IMPORTED => 'Imported from the literature database',
            DatabaseLog::ABSTRACTS_LOADED => 'Loaded abstracts by DOI',
            default => (string) $row->action,
        };
    }

    private static function content(ContentLog $row): string
    {
        if ($row->kind === ContentLog::KIND_PERSON && $row->action === ContentLog::LINKED) {
            return 'Linked a member account to person '.$row->item_id;
        }
        if ($row->kind === ContentLog::KIND_PERSON && $row->action === ContentLog::UNLINKED) {
            return 'Unlinked the member account of person '.$row->item_id;
        }

        if ($row->kind === ContentLog::KIND_SPONSOR) {
            return match ($row->action) {
                ContentLog::CREATED => 'Added sponsor '.$row->item_id,
                ContentLog::EDITED => 'Edited sponsor '.$row->item_id,
                ContentLog::DELETED => 'Removed sponsor '.$row->item_id,
                ContentLog::PUBLISHED => 'Showed sponsor '.$row->item_id,
                ContentLog::HIDDEN => 'Hid sponsor '.$row->item_id,
                ContentLog::AGREEMENT => 'Recorded the agreement of sponsor '.$row->item_id,
                default => (string) $row->action.' sponsor '.$row->item_id,
            };
        }

        if ($row->kind === ContentLog::KIND_PRESS_SOURCE) {
            return match ($row->action) {
                ContentLog::CREATED => 'Added press source '.$row->item_id,
                ContentLog::EDITED => 'Edited press source '.$row->item_id,
                ContentLog::DELETED => 'Removed press source '.$row->item_id,
                default => (string) $row->action.' press source '.$row->item_id,
            };
        }

        if ($row->kind === ContentLog::KIND_PRESS) {
            return match ($row->action) {
                ContentLog::PUBLISHED => 'Showed press headline '.$row->item_id.' to members',
                ContentLog::LEFT_OUT => 'Left out press headline '.$row->item_id,
                ContentLog::HIDDEN => 'Took down press headline '.$row->item_id,
                default => (string) $row->action.' press headline '.$row->item_id,
            };
        }

        if ($row->kind === ContentLog::KIND_SUBMISSION) {
            return match ($row->action) {
                ContentLog::ASSIGNED => 'Asked a reviewer for submission '.$row->item_id,
                ContentLog::UNASSIGNED => 'Removed a reviewer from submission '.$row->item_id,
                ContentLog::REVIEWED => 'Saved a review of submission '.$row->item_id,
                ContentLog::CONFLICT => 'Handed back a review of submission '.$row->item_id.': conflict of interest',
                ContentLog::DECIDED => 'Saved the final decision of submission '.$row->item_id,
                ContentLog::DECISION_REMOVED => 'Removed the saved decision of submission '.$row->item_id.' to change it',
                ContentLog::EDITOR_CONFLICT => 'Handed the decision of submission '.$row->item_id.' to an admin: conflict of interest',
                ContentLog::EDITOR_CLEARED => 'Let the final editor decide submission '.$row->item_id.' again',
                ContentLog::SENT => 'Sent the decision of submission '.$row->item_id.' to its author',
                ContentLog::CONTACT_CHANGED => 'Changed the name or e-mail address of the corresponding author of submission '.$row->item_id,
                ContentLog::LINK_RENEWED => 'Made a new private link for submission '.$row->item_id,
                ContentLog::COPIED => 'Made an abstract draft from submission '.$row->item_id,
                // The item is the conference here.
                ContentLog::EXPORTED => 'Downloaded the accepted abstracts of conference '.$row->item_id,
                ContentLog::DELETED => 'Deleted submission '.$row->item_id,
                // The item is a count here, not an id.
                ContentLog::DELETED_BY_RULE => 'Deleted '.$row->item_id.' old submission(s) by the keeping rules',
                default => (string) $row->action.' submission '.$row->item_id,
            };
        }

        if ($row->kind === ContentLog::KIND_ABSTRACT_CLAIM) {
            return match ($row->action) {
                ContentLog::CONFIRMED => 'Confirmed author claim '.$row->item_id,
                ContentLog::REFUSED => 'Refused author claim '.$row->item_id,
                default => (string) $row->action.' author claim '.$row->item_id,
            };
        }

        if ($row->kind === ContentLog::KIND_PROGRAM) {
            return match ($row->action) {
                ContentLog::CREATED => 'Added program session '.$row->item_id,
                ContentLog::EDITED => 'Edited program session '.$row->item_id,
                ContentLog::DELETED => 'Removed program session '.$row->item_id,
                ContentLog::ROOM_ADDED => 'Added program room '.$row->item_id,
                ContentLog::ROOM_EDITED => 'Edited program room '.$row->item_id,
                ContentLog::ROOM_REMOVED => 'Removed program room '.$row->item_id,
                ContentLog::SLOT_ADDED => 'Added program talk or item '.$row->item_id,
                ContentLog::SLOT_EDITED => 'Edited program talk or item '.$row->item_id,
                ContentLog::SLOT_REMOVED => 'Removed program talk or item '.$row->item_id,
                ContentLog::PUBLISHED => 'Published the program of conference '.$row->item_id,
                ContentLog::HIDDEN => 'Took the program of conference '.$row->item_id.' offline',
                default => (string) $row->action.' program '.$row->item_id,
            };
        }

        if ($row->kind === ContentLog::KIND_ABSTRACT && $row->action === ContentLog::AGREEMENT) {
            return "Changed the presenters' agreement for abstract ".$row->item_id;
        }

        if ($row->kind === ContentLog::KIND_ABSTRACT && $row->action === ContentLog::AGREEMENT_AGAIN) {
            return "Withdrew the presenters' agreement for abstract ".$row->item_id.' again after a restore';
        }
        if ($row->kind === ContentLog::KIND_ABSTRACT && $row->action === ContentLog::HIDDEN_AGAIN) {
            return 'Hid abstract '.$row->item_id.' again after a restore';
        }

        if ($row->kind === ContentLog::KIND_CONFERENCE && $row->action === ContentLog::IMPORTED) {
            return 'Imported abstracts into conference '.$row->item_id.' from a file';
        }

        $verb = match ($row->action) {
            ContentLog::CREATED => 'Created',
            ContentLog::EDITED => 'Edited',
            ContentLog::DELETED => 'Deleted',
            ContentLog::PUBLISHED => 'Published',
            ContentLog::HIDDEN => 'Hid',
            default => null,
        };
        $kind = match ($row->kind) {
            ContentLog::KIND_PAGE => 'page',
            ContentLog::KIND_NEWS => 'news post',
            ContentLog::KIND_PERSON => 'person',
            ContentLog::KIND_NOTICE => 'notice',
            ContentLog::KIND_EVENT => 'event',
            ContentLog::KIND_CONFERENCE => 'conference',
            ContentLog::KIND_ABSTRACT => 'abstract',
            default => null,
        };

        return $verb === null || $kind === null
            ? (string) $row->action.' '.(string) $row->kind.' '.$row->item_id
            : $verb.' '.$kind.' '.$row->item_id;
    }
}
