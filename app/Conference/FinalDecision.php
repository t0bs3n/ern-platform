<?php

namespace App\Conference;

use App\Auth\Permissions;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use App\Models\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The final editor's decision on a submission (R5-10): save it, remove it again ("Change the decision"), hand it to an admin and
 * back. Every write has the same order as ReviewerAssignment and OwnReview: inside a transaction, lock the submission row first,
 * then read the decisions, the reviews and the person (with roles) again, check again (role, not own, the editor conflict, the
 * round) and write. The content log line (ids only: never a result or a word of the feedback) is written in the same
 * transaction, so a review save and a decision save can never overlap. Saving changes no `status` and sends nothing: only
 * sending (R5-11) does.
 *
 * Round: 1 for a `submitted` submission, 2 for a `revised` one, none otherwise (`revising` waits for the author; `accepted` and
 * `rejected` are final).
 */
final class FinalDecision
{
    public const NOTHING_LEFT = 'There is nothing left to decide for this submission.';

    public const NO_FINISHED_REVIEW = 'At least one review must be finished before you decide.';

    public const ALREADY_SAVED = 'A decision is already saved. Change it first.';

    public const NO_DATE = 'Set the date for revised abstracts in the conference first.';

    public const CHOOSE = 'Please choose the final decision.';

    public const FEEDBACK_FOR_REVISE = 'Please write what the authors should change.';

    public const SENT = 'The decision was sent. It can no longer be changed.';

    public const CHANGED = 'Somebody changed the decision meanwhile. This page shows it as it is now. Please read it again.';

    public const MAY_HAVE_ARRIVED = 'An e-mail with this decision may have reached the author already. Please ask the author first. This page now lets you send or change it.';

    public const NO_DECISION = 'There is no saved decision to change.';

    public const CHANGE_FIRST = 'Change the decision first. Then hand it to an admin.';

    public const MAX_FEEDBACK = 4000;

    /** The round that can be decided now, or null. */
    public static function currentRound(Submission $submission): ?int
    {
        return match ($submission->status) {
            Submission::SUBMITTED => 1,
            Submission::REVISED => 2,
            default => null,
        };
    }

    /**
     * The results the final editor may choose in this round: all three in round 1, no "revise" in round 2.
     *
     * @return array<string, string>
     */
    public static function resultsFor(?int $round): array
    {
        $results = SubmissionDecision::RESULTS;
        if ($round === 2) {
            unset($results[SubmissionDecision::REVISE]);
        }

        return $results;
    }

    /** Finished reviews: the ones of a reviewer who left stay finished. @param  iterable<SubmissionReview>  $reviews */
    public static function finished(iterable $reviews): int
    {
        $done = 0;
        foreach ($reviews as $review) {
            if ($review->status === SubmissionReview::DONE) {
                $done++;
            }
        }

        return $done;
    }

    /**
     * "Take over the reviewer comments": the typed feedback with the finished reviews below it, as "Reviewer <n>: <comments>"
     * joined by a blank line. The number is the position among the rows that were not handed back, in the order of section 1
     * (the rows must be ordered by `assigned_at`, `id`). Never a name. Stores nothing. Null when no review is finished.
     *
     * @param  iterable<SubmissionReview>  $reviews
     */
    public static function takeOver(iterable $reviews, string $typed): ?string
    {
        $parts = [];
        $number = 0;
        foreach ($reviews as $review) {
            if ($review->status === SubmissionReview::CONFLICT) {
                continue;
            }
            $number++;
            if ($review->status === SubmissionReview::DONE) {
                $parts[] = 'Reviewer '.$number.': '.trim((string) $review->comments);
            }
        }
        if ($parts === []) {
            return null;
        }
        $typed = trim($typed);

        return ($typed === '' ? '' : $typed."\n\n").implode("\n\n", $parts);
    }

    /**
     * Saves the decision of the current round.
     *
     * @throws FinalDecisionException
     */
    public function save(Submission $submission, User $by, string $result, ?string $feedback): SubmissionDecision
    {
        return DB::transaction(function () use ($submission, $by, $result, $feedback): SubmissionDecision {
            [$locked, $person] = $this->lock($submission, $by);
            $round = self::currentRound($locked);
            if ($round === null) {
                throw new FinalDecisionException(self::NOTHING_LEFT);
            }
            if ($locked->decisions()->where('round', $round)->exists()) {
                throw new FinalDecisionException(self::ALREADY_SAVED);
            }
            if (! array_key_exists($result, self::resultsFor($round))) {
                throw new FinalDecisionException(self::CHOOSE);
            }
            if ($round === 1 && self::finished($locked->reviews()->get()) === 0) {
                throw new FinalDecisionException(self::NO_FINISHED_REVIEW);
            }
            $feedback = $feedback === null || trim($feedback) === '' ? null : trim($feedback);
            if ($result === SubmissionDecision::REVISE) {
                if ($feedback === null) {
                    throw new FinalDecisionException(self::FEEDBACK_FOR_REVISE);
                }
                $conference = $locked->conference()->firstOrFail();
                $due = $conference->revisions_due_on;
                // A revision is accepted until the end of the due day in the conference's zone, so today is still allowed.
                if ($due === null || $due->format('Y-m-d') < CarbonImmutable::now($conference->timezone)->format('Y-m-d')) {
                    throw new FinalDecisionException(self::NO_DATE);
                }
            }
            if ($feedback !== null && mb_strlen($feedback) > self::MAX_FEEDBACK) {
                throw new FinalDecisionException('This is too long. Use at most 4,000 characters.');
            }

            $decision = new SubmissionDecision;
            $decision->forceFill([
                'submission_id' => $locked->id,
                'round' => $round,
                'result' => $result,
                'feedback' => $feedback,
                'decided_by' => $person->id,
                'saved_at' => now(),
            ])->save();
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::DECIDED, $person->id, $locked->id);

            return $decision;
        });
    }

    /**
     * `$seen` is the id of the decision the page showed: another one now is not touched (R5-42).
     *
     * `$knows` is the number of the sending that may have arrived, as the page showed it with its warning (R1-90).
     *
     * "Change the decision": deletes the unsent decision of the current round. Returns what it held, so that the form can be
     * filled again and no text is lost.
     *
     * @return array{result: string, feedback: ?string, arrived: bool}
     *
     * @throws FinalDecisionException
     */
    public function remove(Submission $submission, User $by, int $seen, int $knows = 0): array
    {
        return DB::transaction(function () use ($submission, $by, $seen, $knows): array {
            [$locked, $person] = $this->lock($submission, $by);
            $round = self::currentRound($locked);
            $row = $round === null ? null : $locked->decisions()->where('round', $round)->first();
            if ($row === null) {
                $sent = $round === null && $locked->decisions()->whereNotNull('sent_at')->exists();
                throw new FinalDecisionException($sent ? self::SENT : self::NO_DECISION);
            }
            if ($row->sent_at !== null) {
                throw new FinalDecisionException(self::SENT);
            }
            if ((int) $row->id !== $seen) {
                throw new FinalDecisionException(self::CHANGED);
            }

            if ($row->mayHaveArrived() && (int) $row->send_failures !== $knows) {
                throw new FinalDecisionException(self::MAY_HAVE_ARRIVED);
            }

            $held = ['result' => (string) $row->result, 'feedback' => $row->feedback, 'arrived' => $row->mayHaveArrived()];
            $row->delete();
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::DECISION_REMOVED, $person->id, $locked->id);

            return $held;
        });
    }

    /**
     * "I cannot decide this: conflict of interest": only the holder of the final editor role. Refused while an unsent decision
     * of the current round exists. Pressed again, nothing changes. Returns whether anything changed.
     *
     * @throws FinalDecisionException
     */
    public function declareConflict(Submission $submission, User $by): bool
    {
        return DB::transaction(function () use ($submission, $by): bool {
            $locked = $this->lockedSubmission($submission);
            if (SubmissionConflicts::declared($by, $locked)) {
                return false;
            }
            $person = $this->person($by, $locked);
            if (! $person->hasRole(Role::FinalEditor)) {
                throw new FinalDecisionException('', 403);
            }
            $round = self::currentRound($locked);
            if ($round === null) {
                throw new FinalDecisionException(self::NOTHING_LEFT);
            }
            if ($locked->decisions()->where('round', $round)->exists()) {
                throw new FinalDecisionException(self::CHANGE_FIRST);
            }

            DB::table('submission_editor_conflicts')->insert(['submission_id' => $locked->id, 'user_id' => $person->id]);
            $locked->forceFill(['editor_conflict' => true])->save();
            // An open review of the same person is handed back with it, so that the place is free for somebody else (R5-43).
            $open = $locked->reviews()->where('reviewer_id', $person->id)->where('status', SubmissionReview::OPEN)->first();
            if ($open !== null) {
                $open->forceFill(['status' => SubmissionReview::CONFLICT, 'recommendation' => null, 'comments' => null, 'completed_at' => null])->save();
                ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::CONFLICT, $person->id, $locked->id);
            }
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::EDITOR_CONFLICT, $person->id, $locked->id);

            return true;
        });
    }

    /**
     * "Let the final editor decide again": only an admin who does not hold the final editor role. Returns whether anything changed.
     *
     * @throws FinalDecisionException
     */
    public function clearConflict(Submission $submission, User $by): bool
    {
        return DB::transaction(function () use ($submission, $by): bool {
            $locked = $this->lockedSubmission($submission);
            $person = $this->person($by, $locked);
            if (! $person->hasRole(Role::Admin) || $person->hasRole(Role::FinalEditor)) {
                throw new FinalDecisionException('', 403);
            }
            if (! $locked->editor_conflict) {
                return false;
            }

            $locked->forceFill(['editor_conflict' => false])->save();
            // Only for whoever holds the role now. A person who declared a conflict and gave the role away stays out (R5-43),
            // and so does everybody who handed back a review of it because of a conflict (R5-45).
            DB::table('submission_editor_conflicts')->where('submission_id', $locked->id)
                ->whereIn('user_id', UserRole::query()->where('role', Role::FinalEditor->value)->select('user_id'))
                ->whereNotIn('user_id', $locked->reviews()->where('status', SubmissionReview::CONFLICT)->pluck('reviewer_id')->filter()->all())->delete();
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::EDITOR_CLEARED, $person->id, $locked->id);

            return true;
        });
    }

    /**
     * The first step of a decision, a change or a sending (DecisionSender uses it too): the submission locked, the person as they are now. Refuses without the role,
     * for their own submission and, for a holder of the final editor role, while the conflict is declared (403).
     *
     * @return array{0: Submission, 1: User}
     */
    public function lock(Submission $submission, User $by): array
    {
        $locked = $this->lockedSubmission($submission);
        $person = $this->person($by, $locked);
        if (! $person->hasRole(...Permissions::GATES['decide-submissions'])
            || ($locked->editor_conflict && $person->hasRole(Role::FinalEditor))) {
            throw new FinalDecisionException('', 403);
        }

        return [$locked, $person];
    }

    public function lockedSubmission(Submission $submission): Submission
    {
        $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();
        if ($locked === null || $locked->isDraft()) {
            throw new FinalDecisionException('', 404);
        }

        return $locked;
    }

    /** The person as they are now (a role or the membership may have gone since the page was opened), never the author, and nobody who declared a conflict of interest (R5-43). */
    private function person(User $by, Submission $locked): User
    {
        $person = User::query()->with('roles')->find($by->id);
        if ($person === null || SubmissionConflicts::isHidden($person, $locked)) {
            throw new FinalDecisionException('', 403);
        }

        return $person;
    }
}
