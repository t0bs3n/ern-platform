<?php

namespace App\Assembly;

use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a member sees under "Open votes" on the assembly page (R8-13). For each open vote of an open assembly: the vote, the
 * reason this member may not vote now (`Eligibility::check()`, the one rule, or null) and, only when the member may vote right
 * now in an election, the candidates. A member who may not vote never gets the names (Tobi, 9 December 2026). Reads no ballot
 * or voter table itself and counts nothing.
 */
class OpenVotes
{
    /** @return list<array{vote: AssemblyVote, reason: ?string, candidates: Collection<int, AssemblyCandidate>}> */
    public static function forMember(Assembly $assembly, User $member): array
    {
        if (! $assembly->isOpen()) {
            return [];
        }
        $eligibility = app(Eligibility::class);
        $items = [];
        $votes = AssemblyVote::query()->where('assembly_id', $assembly->id)->where('status', AssemblyVote::OPEN)
            ->orderBy('position')->orderBy('id')->get();
        foreach ($votes as $vote) {
            $reason = $eligibility->check($member, $vote);
            $candidates = $reason === null && $vote->electsPeople() ? $vote->candidates()->get() : new Collection;
            $items[] = ['vote' => $vote, 'reason' => $reason, 'candidates' => $candidates];
        }

        return $items;
    }
}
