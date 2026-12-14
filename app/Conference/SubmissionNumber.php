<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\Submission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reference number of a submission, "ERNC28-001" (R5-02). Given at "Submit now", after SubmissionLink::issue(), inside the
 * caller's transaction. A number is never given twice once it reached someone (decided by Tobi on 13 December 2026): the
 * conference row holds the next number, is locked while one is taken, and the counter only goes up, also when a submission is
 * deleted later. A submit that fails rolls the counter back with it (the number never reached anyone). A clash with an existing
 * reference burns that number and tries once more.
 *
 * Lock order (InnoDB deadlocks otherwise): a caller (R5-03, R5-04) calls lockConference() FIRST in its transaction, before
 * SubmissionLink::issue() makes the insert. assign() calls it again, which is harmless in the same transaction, but a lock taken
 * only after the insert can wait on a rival that holds the conference row and waits on the unique key.
 */
final class SubmissionNumber
{
    /** The reference of an abstract (`ref`) holds 40 characters, and R5-14 copies the number there. */
    public const MAX_LENGTH = 40;

    /** Locks the conference row until the end of the caller's transaction. Call it before any insert of a submission. */
    public static function lockConference(int $conferenceId): Conference
    {
        return Conference::query()->whereKey($conferenceId)->lockForUpdate()->firstOrFail();
    }

    public static function assign(Submission $submission): string
    {
        if ($submission->reference !== null) {
            throw new LogicException('The submission already has a reference number.');
        }

        return DB::transaction(function () use ($submission): string {
            $conference = self::lockConference((int) $submission->conference_id);

            for ($try = 1; ; $try++) {
                $number = (int) $conference->submissions_next_number;
                $reference = strtoupper((string) $conference->name).'-'.sprintf('%03d', $number);
                if (mb_strlen($reference) > self::MAX_LENGTH) {
                    throw new LogicException('The reference number is longer than '.self::MAX_LENGTH.' characters.');
                }

                // The counter moves first and stays moved when the save below is rolled back to its savepoint.
                Conference::query()->whereKey($conference->id)->toBase()->update(['submissions_next_number' => $number + 1]);
                $conference->submissions_next_number = $number + 1;

                try {
                    DB::transaction(fn () => $submission->forceFill(['reference' => $reference])->save());
                } catch (UniqueConstraintViolationException $e) {
                    $submission->forceFill(['reference' => null]);
                    if ($try >= 2) {
                        throw $e;
                    }

                    continue;
                }

                return $reference;
            }
        });
    }
}
