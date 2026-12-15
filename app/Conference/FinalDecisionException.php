<?php

namespace App\Conference;

use RuntimeException;

/**
 * A refusal of FinalDecision with the sentence for the person. `$abort` is set when the page must answer with that status
 * instead (403 for a role or an own submission found inside the lock, 404 for a draft or a row that is gone).
 */
final class FinalDecisionException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $abort = null)
    {
        parent::__construct($message);
    }
}
