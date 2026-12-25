<?php

namespace App\Assembly;

use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use PDOException;
use SensitiveParameter;

/**
 * The one place a ballot is cast (R8-11, docs/DATA_MODEL.md "Secret ballots" points 1 to 5). One transaction: the vote row is
 * locked (read only, never saved), eligibility is checked inside the lock, the `assembly_voters` row is written, then the ballot
 * with a random id. Either both rows exist or neither. Nothing else is written: no log line, no counter, no cache key, no session
 * value, no event, no queued job, no time.
 *
 * Both methods answer `null` (counted) or the words of the refusal. They never answer the ballot id. The member is always the
 * signed-in account the caller passes. The raw input is checked here, not by the framework's validator (its exception would send
 * the input back through the session). The choice parameters are sensitive, so no trace shows them. A database error is
 * replaced by `BallotNotStored`, without message, bindings or previous exception.
 */
class CastBallot
{
    public const CHOICE_ANSWER = 'Choose Yes, No or Abstain.';

    public const CHOICE_NONE = 'Choose at least one candidate, or press "Abstain".';

    /** The end of the form did not arrive (R1-86). Nothing is counted. */
    public const NOT_COMPLETE = 'Your vote did not arrive completely, so it was not counted. Please choose again and press "Cast my vote".';

    public const CHOICE_TOO_MANY = 'You have %d votes. Choose at most %d candidates.';

    public const CHOICE_TOO_MANY_ONE = 'You have 1 vote. Choose at most 1 candidate.';

    public const CHOICE_TWICE = 'Choose each candidate only once.';

    public const CHOICE_NOT_ON_BALLOT = 'This candidate is not on this ballot.';

    public const ANSWERS = ['yes', 'no', 'abstain'];

    public function __construct(private readonly Eligibility $eligibility) {}

    public function question(User $member, AssemblyVote $vote, #[SensitiveParameter] mixed $answer): ?string
    {
        return $this->cast($member, $vote, function (AssemblyVote $locked) use ($answer): string|array {
            if ($locked->kind !== AssemblyVote::QUESTION) {
                return Eligibility::NOT_OPEN;
            }
            if (! is_string($answer) || ! in_array($answer, self::ANSWERS, true)) {
                return self::CHOICE_ANSWER;
            }

            return ['answer' => $answer, 'choices' => null];
        });
    }

    public function election(User $member, AssemblyVote $vote, #[SensitiveParameter] mixed $candidateIds): ?string
    {
        return $this->cast($member, $vote, function (AssemblyVote $locked) use ($candidateIds): string|array {
            if ($locked->kind !== AssemblyVote::ELECTION) {
                return Eligibility::NOT_OPEN;
            }

            return $this->electionChoice($locked, $candidateIds);
        });
    }

    /**
     * Stores nothing and says why (R1-86): "Cast my vote" in an election without a choice (only "Abstain" gives an empty ballot), or
     * a form that did not arrive completely. Who has voted already, or may not vote, reads that instead.
     */
    public function refuse(User $member, AssemblyVote $vote, string $why): string
    {
        return (string) $this->cast($member, $vote, fn (): string => $why);
    }

    /** @param  \Closure(AssemblyVote): (string|array{answer: ?string, choices: ?string})  $choose  The words of a refusal, or the two ballot values. */
    private function cast(User $member, AssemblyVote $vote, #[SensitiveParameter] \Closure $choose): ?string
    {
        try {
            return DB::transaction(function () use ($member, $vote, $choose): ?string {
                $locked = AssemblyVote::query()->lockForUpdate()->find($vote->id);
                if ($locked === null) {
                    return Eligibility::NOT_OPEN;
                }
                $reason = $this->eligibility->check($member, $locked);
                if ($reason !== null) {
                    return $reason;
                }
                $values = $choose($locked);
                if (is_string($values)) {
                    return $values;
                }
                try {
                    AssemblyVoter::query()->insert(['vote_id' => $locked->id, 'user_id' => $member->id]);
                } catch (UniqueConstraintViolationException) {
                    // Two tabs, a double click, a race the lock did not cover: the key says it.
                    return Eligibility::VOTED;
                }
                AssemblyBallot::query()->insert(['id' => bin2hex(random_bytes(16)), 'vote_id' => $locked->id] + $values);

                return null;
            }, 3);
        } catch (QueryException|PDOException|DeadlockException|LostConnectionException) {
            // The connection can break directly after the save: then the vote is counted, and "Not counted" would be wrong (R1-86).
            if (rescue(fn () => AssemblyVoter::query()->where('vote_id', $vote->id)->where('user_id', $member->id)->exists(), false, report: false)) {
                return Eligibility::VOTED;
            }
            // Without the message (the failed query with its values) and without a previous exception.
            throw new BallotNotStored;
        }
    }

    /** @return string|array{answer: null, choices: string} */
    private function electionChoice(AssemblyVote $locked, #[SensitiveParameter] mixed $candidateIds): string|array
    {
        if ($candidateIds === null || $candidateIds === []) {
            return ['answer' => null, 'choices' => ''];
        }
        if (! is_array($candidateIds)) {
            return self::CHOICE_NOT_ON_BALLOT;
        }
        $ids = [];
        foreach ($candidateIds as $id) {
            if (is_int($id) && $id >= 0) {
                $id = (string) $id;
            }
            if (! is_string($id) || preg_match('/^[0-9]{1,10}$/', $id) !== 1) {
                return self::CHOICE_NOT_ON_BALLOT;
            }
            $ids[] = (int) $id;
        }
        $places = max(1, (int) $locked->places);
        if (count($ids) > $places) {
            return $places === 1 ? self::CHOICE_TOO_MANY_ONE : sprintf(self::CHOICE_TOO_MANY, $places, $places);
        }
        if (count(array_unique($ids)) !== count($ids)) {
            return self::CHOICE_TWICE;
        }
        $known = AssemblyCandidate::query()->where('vote_id', $locked->id)->whereIn('id', $ids)->count();
        if ($known !== count($ids)) {
            return self::CHOICE_NOT_ON_BALLOT;
        }
        sort($ids);

        return ['answer' => null, 'choices' => implode(',', $ids)];
    }
}
