<?php

namespace App\Assembly;

use App\Models\Assembly;
use App\Models\AssemblyVote;

/**
 * The votes of an assembly that are still open, or closed but not confirmed. "End the assembly" is refused while there is one
 * (R8-10, R8-11). Resolved from the container, so a test can bind another answer.
 */
class UnfinishedVotes
{
    public function count(Assembly $assembly): int
    {
        return AssemblyVote::query()->where('assembly_id', $assembly->id)->whereIn('status', AssemblyVote::UNFINISHED)->count();
    }
}
