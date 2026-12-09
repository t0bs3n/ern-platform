<?php

namespace App\Teaching;

use RuntimeException;

/** A rule of the proposal workflow found under the row lock (R3-17). The message goes to one field of the page. */
final class ProposalRefused extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
