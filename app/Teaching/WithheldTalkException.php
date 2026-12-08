<?php

namespace App\Teaching;

use RuntimeException;

/**
 * Thrown when a teaching unit would be saved with the title of a withheld ERNC26 talk. A last line
 * of defense: the editor (R3-02) checks first and shows the message on the title field.
 */
class WithheldTalkException extends RuntimeException
{
    public function __construct(string $message = WithheldTalks::MESSAGE)
    {
        parent::__construct($message);
    }
}
