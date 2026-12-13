<?php

namespace App\Conference;

use RuntimeException;

/** A refusal of ReviewerAssignment with the sentence for the person. `$missing` means "nothing to find here": the page answers 404. */
final class ReviewerAssignmentException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $missing = false)
    {
        parent::__construct($message);
    }
}
