<?php

namespace App\Conference;

use RuntimeException;

/** An author claim (R4-35) that the rules refuse. The message is the sentence the person reads; `field` ties it to a form field. */
final class ClaimRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'claim')
    {
        parent::__construct($message);
    }
}
