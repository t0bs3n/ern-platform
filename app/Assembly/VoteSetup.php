<?php

namespace App\Assembly;

use App\Members\MailingRecipients;
use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one place a vote is prepared (R8-12): created, changed, given its subject, candidates and left-out members. Drafts only.
 * Every method runs in one transaction: the assembly row is locked first, then the vote row (the lock order of casting and closing),
 * and the status is read inside the lock. A method answers `null` when it worked or the words of the refusal; `create` answers the
 * new vote or the words. Nothing here reads or writes the voter and ballot tables, and nothing is logged for a draft.
 */
class VoteSetup
{
    public const NOT_PREPARABLE = 'Votes can be prepared only for an invited assembly or during it.';

    public const ONLY_DRAFT = 'Only a draft vote can be changed.';

    public const GONE = 'Nothing changed: the vote is gone already.';

    public const NO_SUBJECT_TOPIC = 'This topic does not name a member.';

    public const ONLY_QUESTION = 'Members can be left out of a question only.';

    public const ONLY_ELECTION = 'Candidates belong to an election only.';

    public const NOT_ELECTABLE = 'Only ordinary members can be elected to the board (statutes § 9).';

    public const CANDIDATE_TWICE = 'This member is a candidate already.';

    public const LEFT_OUT_TWICE = 'This member is left out already.';

    public const CHAIR_PLACES = 'An election for 1st Chair or 2nd Chair fills one place.';

    public const WHOLE_PLACES = 'An election of the whole board fills at least two places.';

    public const MAX_CANDIDATES = 30;

    public const TOO_MANY_CANDIDATES = 'An election can have at most 30 candidates.';

    /**
     * A new draft at the end of the list. A question takes `title` and `topic`, an election `title` and `places`.
     *
     * @param  array<string, mixed>  $values
     */
    public function create(Assembly $assembly, string $kind, array $values): AssemblyVote|string
    {
        return DB::transaction(function () use ($assembly, $kind, $values): AssemblyVote|string {
            $locked = $this->lockAssembly($assembly);
            if (is_string($locked)) {
                return $locked;
            }
            $fields = $this->fields($locked, $kind, $values);
            if (is_string($fields)) {
                return $fields;
            }
            $position = (int) AssemblyVote::query()->where('assembly_id', $locked->id)->max('position') + 1;
            $vote = (new AssemblyVote)->forceFill($fields + [
                'assembly_id' => $locked->id, 'position' => $position, 'kind' => $kind, 'status' => AssemblyVote::DRAFT,
            ]);
            $vote->save();

            return $vote;
        });
    }

    /** @param  array<string, mixed>  $values */
    public function update(Assembly $assembly, AssemblyVote $vote, array $values, ?\Closure $unchanged = null): ?string
    {
        return $this->inDraft($assembly, $vote, function (Assembly $locked, AssemblyVote $draft) use ($values, $unchanged): ?string {
            // Throws when the form is older than the row (R1-78).
            $unchanged === null ?: $unchanged($draft);
            $fields = $this->fields($locked, (string) $draft->kind, $values);
            if (is_string($fields)) {
                return $fields;
            }
            $topic = VoteTopic::from($fields['topic']);
            // A topic without a member empties the member; a member who does not fit the new topic is dropped too.
            if ($draft->subject_user_id !== null && (! $topic->needsSubject() || $topic->subjectError((int) $draft->subject_user_id) !== null)) {
                $fields['subject_user_id'] = null;
            }
            $draft->forceFill($fields)->save();

            return null;
        });
    }

    /** Chooses the member a vote is about (`null` clears). The member is left out by `Eligibility` itself, so a left-out row for them goes. */
    public function setSubject(Assembly $assembly, AssemblyVote $vote, ?int $memberId): ?string
    {
        return $this->inDraft($assembly, $vote, function (Assembly $locked, AssemblyVote $draft) use ($memberId): ?string {
            $topic = VoteTopic::tryFrom((string) $draft->topic);
            if ($draft->kind !== AssemblyVote::QUESTION || $topic === null || ! $topic->needsSubject()) {
                return self::NO_SUBJECT_TOPIC;
            }
            if ($memberId !== null) {
                $error = $topic->subjectError($memberId);
                if ($error !== null) {
                    return $error;
                }
                AssemblyVoteExclusion::query()->where('vote_id', $draft->id)->where('user_id', $memberId)->delete();
            }
            $draft->forceFill(['subject_user_id' => $memberId])->save();

            return null;
        });
    }

    /** "Also leave out": a current member besides the subject, only when the board decided so. */
    public function leaveOut(Assembly $assembly, AssemblyVote $vote, int $memberId): ?string
    {
        return $this->inDraft($assembly, $vote, function (Assembly $locked, AssemblyVote $draft) use ($memberId): ?string {
            if ($draft->kind !== AssemblyVote::QUESTION) {
                return self::ONLY_QUESTION;
            }
            if ((new MailingRecipients)->query()->whereKey($memberId)->doesntExist()) {
                return VoteTopic::NOT_A_MEMBER;
            }
            $already = AssemblyVoteExclusion::query()->where('vote_id', $draft->id)->where('user_id', $memberId)->exists();
            $board = VoteTopic::fromVote($draft->topic)?->leavesOutBoard() && in_array($memberId, VoteTopic::boardAccountIds(), true);
            if ($already || $board || (int) $draft->subject_user_id === $memberId) {
                return self::LEFT_OUT_TWICE;
            }
            (new AssemblyVoteExclusion)->forceFill(['vote_id' => $draft->id, 'user_id' => $memberId])->save();

            return null;
        });
    }

    public function takeBack(Assembly $assembly, AssemblyVote $vote, int $memberId): ?string
    {
        return $this->inDraft($assembly, $vote, function (Assembly $locked, AssemblyVote $draft) use ($memberId): ?string {
            AssemblyVoteExclusion::query()->where('vote_id', $draft->id)->where('user_id', $memberId)->delete();

            return null;
        });
    }

    /** Adds an approved, current, ordinary member to an election (one candidate for one place becomes a question when the vote opens, R8-31). The name is copied (cut to 250) and the list is numbered again. */
    public function addCandidate(Assembly $assembly, AssemblyVote $vote, int $memberId): ?string
    {
        return $this->inDraft($assembly, $vote, function (Assembly $locked, AssemblyVote $draft) use ($memberId): ?string {
            if ($draft->kind !== AssemblyVote::ELECTION) {
                return self::ONLY_ELECTION;
            }
            $member = (new MailingRecipients)->query()->whereKey($memberId)->where('membership_kind', MembershipKind::Ordinary->value)->first();
            if ($member === null || ! MembershipKind::mayVote($member)) {
                return self::NOT_ELECTABLE;
            }
            if (AssemblyCandidate::query()->where('vote_id', $draft->id)->where('user_id', $member->id)->exists()) {
                return self::CANDIDATE_TWICE;
            }
            if (AssemblyCandidate::query()->where('vote_id', $draft->id)->count() >= self::MAX_CANDIDATES) {
                return self::TOO_MANY_CANDIDATES;
            }
            (new AssemblyCandidate)->forceFill([
                'vote_id' => $draft->id, 'user_id' => $member->id, 'name' => mb_substr($member->full_name, 0, 250), 'position' => 255,
            ])->save();
            $this->renumber($draft);

            return null;
        });
    }

    public function removeCandidate(Assembly $assembly, AssemblyVote $vote, int $candidateId): ?string
    {
        return $this->inDraft($assembly, $vote, function (Assembly $locked, AssemblyVote $draft) use ($candidateId): ?string {
            AssemblyCandidate::query()->where('vote_id', $draft->id)->whereKey($candidateId)->delete();
            $this->renumber($draft);

            return null;
        });
    }

    /**
     * Numbers the candidates 1, 2, 3 ... by last name, first name and account id. Rows without an account (the member left ERN)
     * keep the place they had; the others fill the remaining places in order.
     */
    private function renumber(AssemblyVote $vote): void
    {
        $rows = AssemblyCandidate::query()->where('vote_id', $vote->id)->orderBy('position')->orderBy('id')->get();
        $linked = $rows->whereNotNull('user_id');
        $order = $linked->isEmpty() ? [] : User::query()->whereIn('id', $linked->pluck('user_id'))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')->pluck('id')->all();
        $queue = [];
        foreach ($order as $userId) {
            $queue[] = $linked->firstWhere('user_id', $userId);
        }
        $place = 0;
        foreach ($rows as $row) {
            $place++;
            $chosen = $row->user_id === null ? $row : array_shift($queue);
            if ((int) $chosen->position !== $place) {
                $chosen->forceFill(['position' => $place])->save();
            }
        }
    }

    /**
     * The checked fields of a vote, or the words of the refusal. The majority comes from the topic and is never typed.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string
     */
    private function fields(Assembly $assembly, string $kind, array $values): array|string
    {
        $title = mb_substr(trim((string) ($values['title'] ?? '')), 0, 300);
        if ($kind === AssemblyVote::ELECTION) {
            $places = max(1, min(9, (int) ($values['places'] ?? 1)));
            $part = $values['board_part'] ?? null;
            $part = is_string($part) && in_array($part, [BoardUpdate::WHOLE, BoardUpdate::CHAIR1, BoardUpdate::CHAIR2], true) ? $part : null;
            if (in_array($part, [BoardUpdate::CHAIR1, BoardUpdate::CHAIR2], true) && $places !== 1) {
                return self::CHAIR_PLACES;
            }
            if ($part === BoardUpdate::WHOLE && $places < 2) {
                return self::WHOLE_PLACES;
            }

            return [
                'topic' => VoteTopic::Election->value, 'title' => $title, 'places' => $places, 'board_part' => $part,
                'majority' => VoteTopic::SIMPLE,
            ];
        }
        $topic = VoteTopic::tryFrom((string) ($values['topic'] ?? ''));
        if ($topic === null || $topic === VoteTopic::Election) {
            return 'Choose a topic from the list.';
        }
        if (! $topic->namedBy($assembly)) {
            return VoteTopic::NOT_NAMED;
        }

        return ['topic' => $topic->value, 'title' => $title, 'places' => null, 'board_part' => null, 'majority' => $topic->majority()];
    }

    private function lockAssembly(Assembly $assembly): Assembly|string
    {
        $locked = Assembly::query()->lockForUpdate()->find($assembly->id);

        return $locked === null || ! in_array($locked->status, [Assembly::INVITED, Assembly::OPEN], true) ? self::NOT_PREPARABLE : $locked;
    }

    /**
     * Locks the assembly, then the vote, reads both statuses inside the lock and runs the change on a draft.
     *
     * @param  \Closure(Assembly, AssemblyVote): ?string  $change
     */
    private function inDraft(Assembly $assembly, AssemblyVote $vote, \Closure $change): ?string
    {
        return DB::transaction(function () use ($assembly, $vote, $change): ?string {
            $locked = $this->lockAssembly($assembly);
            if (is_string($locked)) {
                return $locked;
            }
            $draft = AssemblyVote::query()->lockForUpdate()->where('assembly_id', $locked->id)->find($vote->id);
            if ($draft === null) {
                return self::GONE;
            }
            if (! $draft->isDraft()) {
                return self::ONLY_DRAFT;
            }

            return $change($locked, $draft);
        });
    }
}
