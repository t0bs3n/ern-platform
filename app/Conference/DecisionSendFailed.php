<?php

namespace App\Conference;

use RuntimeException;

/**
 * The e-mail of a decision could not be sent (R5-11). Thrown inside the transaction of the sending, so that everything is rolled
 * back: the old link works, nothing says "sent". It carries no message of the mail server (that can hold the address); the
 * class name of the real error is logged, nothing else.
 */
final class DecisionSendFailed extends RuntimeException
{
    public const MESSAGE = 'The e-mail could not be sent. Nothing was changed. Please try again later.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
