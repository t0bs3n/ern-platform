<?php

namespace App\Conference;

use App\Auth\Permissions;
use App\Enums\Role;
use App\Mail\SubmissionLinkMoved;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use App\Models\UserRole;
use App\Teaching\ContactChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * A new private link and a changed name or address of a submission, by the conference team (R5-13), the copy of
 * App\Teaching\ProposalContact with one difference: the link e-mail is sent INSIDE the transaction (as DecisionSender does), so a
 * failed e-mail changes nothing and the old link keeps working. Every write has the same order as FinalDecision: inside a
 * transaction, the submission row is locked first and nothing else, the person is read again with the roles, everything is checked
 * again (role, not their own, not a draft) and then written. The content log lines are written in the same transaction.
 * The token lives only in a local variable: never logged, flashed, put in the session or passed to a job. Log lines hold ids only.
 */
final class SubmissionContact
{
    public const STALE = 'Someone else changed this submission in the meantime.';

    public const MAIL_FAILED = 'The e-mail could not be sent. Nothing was changed. Please try again later.';

    public const REVIEW_TEAM = 'This submission belongs to a member of the review team. Ask an admin of the board.';

    /**
     * The hash that the contact form sends back, to see whether name or address changed in the meantime. An HMAC with the app key,
     * not a plain hash, so that the page does not carry a hash of the address that anyone could test guesses against.
     */
    public static function contactHash(?string $name, ?string $email): string
    {
        return hash_hmac('sha256', 'submission-contact'."\n".(string) $name."\n".mb_strtolower(trim((string) $email)), (string) config('app.key'));
    }

    /**
     * Makes a new token (the old link stops at once) and sends it to the stored address, in one transaction.
     *
     * @throws SubmissionContactRefused
     */
    public static function renewLink(Submission $submission, User $by): void
    {
        DB::transaction(function () use ($submission, $by): void {
            [$locked, $person] = self::lock($submission, $by);
            $token = SubmissionLink::issue($locked);
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::LINK_RENEWED, $person->id, $locked->id);
            self::send($locked, (string) $locked->email, $token, SubmissionLinkMoved::RENEWED, 'link');
        });
    }

    /**
     * @param  string  $name  Trimmed.
     * @param  string  $email  Trimmed.
     *
     * @throws SubmissionContactRefused
     */
    public static function changeContact(Submission $submission, string $name, string $email, string $seenHash, User $by): ContactChange
    {
        return DB::transaction(function () use ($submission, $name, $email, $seenHash, $by): ContactChange {
            [$locked, $person] = self::lock($submission, $by);
            if (! hash_equals(self::contactHash($locked->author_name, $locked->email), $seenHash)) {
                throw new SubmissionContactRefused('contact', self::STALE);
            }

            $newName = trim($name);
            $newEmail = Str::lower(trim($email));
            $oldEmail = (string) $locked->email;
            $nameChanged = $newName !== (string) $locked->author_name;
            $emailChanged = $newEmail !== Str::lower(trim($oldEmail));

            if (! $nameChanged && ! $emailChanged) {
                return new ContactChange(false, false, $oldEmail, null);
            }
            if ($emailChanged && self::belongsToReviewTeam($locked)) {
                throw new SubmissionContactRefused('contact', self::REVIEW_TEAM);
            }

            // `user_id`, the status, the reference and every date stay. The model stores the address in lower case.
            $locked->forceFill(['author_name' => $newName, 'email' => $emailChanged ? $newEmail : $oldEmail])->save();
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::CONTACT_CHANGED, $person->id, $locked->id);
            if ($emailChanged) {
                $token = SubmissionLink::issue($locked);
                ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::LINK_RENEWED, $person->id, $locked->id);
                self::send($locked, (string) $locked->email, $token, SubmissionLinkMoved::ADDRESS, 'contact');
            }

            return new ContactChange($nameChanged, $emailChanged, $oldEmail, null);
        });
    }

    /** The conference's name and the submission's reference, for the notice to the old address. @return array{0: string, 1: string} */
    public static function labels(Submission $submission): array
    {
        return [(string) Conference::query()->whereKey($submission->conference_id)->value('name'), (string) $submission->reference];
    }

    /**
     * The first step: the submission locked (of this conference only: nothing else is locked), the person as they are now.
     *
     * @return array{0: Submission, 1: User}
     *
     * @throws SubmissionContactRefused
     */
    private static function lock(Submission $submission, User $by): array
    {
        $locked = Submission::query()->where('conference_id', $submission->conference_id)->whereKey($submission->id)->lockForUpdate()->first();
        if ($locked === null) {
            throw new SubmissionContactRefused('contact', '', 404);
        }
        $person = User::query()->with('roles')->find($by->id);
        if ($person === null || ! $person->hasRole(...Permissions::GATES['manage-conference']) || SubmissionConflicts::isHidden($person, $locked)) {
            throw new SubmissionContactRefused('contact', '', 403);
        }
        if ($locked->isDraft()) {
            throw new SubmissionContactRefused('contact', '', 404);
        }

        return [$locked, $person];
    }

    /**
     * Whether the submission belongs, by account or by its stored address, to a person who holds a role of the review team
     * (conference team, final editor, admin or reviewer): a change of address would let that person read the reviews of their
     * own abstract.
     */
    private static function belongsToReviewTeam(Submission $locked): bool
    {
        $roles = collect([...Permissions::GATES['see-submissions'], ...Permissions::GATES['review-submissions']])
            ->map(fn (Role $role) => $role->value)->unique()->values()->all();
        $held = UserRole::query()->whereIn('role', $roles);
        $address = mb_strtolower(trim((string) $locked->email));

        return $held->whereIn('user_id', User::query()->select('id')->where(function ($people) use ($locked, $address) {
            if ($locked->user_id !== null) {
                $people->where('id', $locked->user_id);
            }
            if ($address !== '') {
                $people->orWhereRaw('lower(trim(email)) = ?', [$address]);
            }
        }))->exists();
    }

    /**
     * Sends the link at once to the bare address, inside the transaction. A failure is logged with the error class and the
     * submission id only and undoes everything by throwing.
     *
     * @throws SubmissionContactRefused
     */
    private static function send(Submission $locked, string $email, #[\SensitiveParameter] string $token, string $reason, string $field): void
    {
        [$conference, $reference] = self::labels($locked);
        try {
            Mail::to($email)->send(new SubmissionLinkMoved($conference, $reference, SubmissionLink::url($token), $reason));
        } catch (Throwable $e) {
            Log::warning('An e-mail about a submission link could not be sent.', ['submission' => $locked->id, 'error' => $e::class]);

            throw new SubmissionContactRefused($field, self::MAIL_FAILED);
        }
    }
}
