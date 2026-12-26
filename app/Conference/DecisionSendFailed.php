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

    public const UNCLEAR = 'The mail server took the e-mail but did not confirm it, so it may have arrived. It is not marked as sent, it does not go out again by itself, and the link in that e-mail does not work. Ask the author before you send it again.';

    /** @param  bool  $unclear  the mail server had the whole e-mail and did not answer (R1-86) */
    public function __construct(public readonly bool $unclear = false)
    {
        parent::__construct($unclear ? self::UNCLEAR : self::MESSAGE);
    }
}
