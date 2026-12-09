<?php

namespace App\Assembly;

use App\Models\Assembly;

/**
 * The votes of an assembly that are still open, or closed but not confirmed. "End the assembly" is refused while there is one
 * (R8-10). The votes come with R8-11, so until then there are none and the answer is 0. R8-11 fills this in (status `open` or
 * `closed`). Resolved from the container, so a test can bind another answer.
 */
class UnfinishedVotes
{
    public function count(Assembly $assembly): int
    {
        return 0;
    }
}
