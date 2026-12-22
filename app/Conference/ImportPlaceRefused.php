<?php

namespace App\Conference;

use RuntimeException;

/** A session was changed between the check of the file and the import (R4-17). Holds the row number and a fixed word only. */
final class ImportPlaceRefused extends RuntimeException
{
    public function __construct(public readonly int $row, public readonly string $reason)
    {
        parent::__construct('Row '.$row);
    }
}
