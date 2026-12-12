<?php

namespace App\Teaching;

use RuntimeException;

/**
 * Thrown when a teaching unit would be saved with the title of a withheld ERNC26 talk, or an abstract with
 * that title would be saved with a recording field (R4-03, with `WithheldTalks::RECORDING_MESSAGE`). A last
 * line of defense: the editors check first and show the message on the field.
 */
class WithheldTalkException extends RuntimeException
{
    public function __construct(string $message = WithheldTalks::MESSAGE)
    {
        parent::__construct($message);
    }
}
