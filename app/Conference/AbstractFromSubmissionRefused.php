<?php

namespace App\Conference;

use RuntimeException;

/** The role of the person was gone when the abstract drafts were made, found inside the transaction (R5-14). The page answers with the status. */
final class AbstractFromSubmissionRefused extends RuntimeException
{
    public function __construct(public readonly int $abort = 403)
    {
        parent::__construct('Not allowed.');
    }
}
