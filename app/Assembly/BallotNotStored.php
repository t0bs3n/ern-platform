<?php

namespace App\Assembly;

use RuntimeException;

/**
 * Thrown when casting a ballot failed in the database (R8-11). It has a fixed message, no previous exception and no context:
 * the framework's error log would otherwise write the failed query with its values (the choice) next to the member's id. Both
 * rows are rolled back, so the member can vote again.
 */
final class BallotNotStored extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The ballot was not stored.', 0, null);
    }
}
