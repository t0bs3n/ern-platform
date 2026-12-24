<?php

namespace App\Database;

use RuntimeException;

/**
 * An e-mail of the saved-search job could not be sent (R6-08). Thrown out of the member's transaction so that the stop link and the
 * times roll back. It keeps the class and the SMTP code only, never the message (which can hold an address).
 */
final class DigestSendFailed extends RuntimeException
{
    /**
     * @param  bool  $forGood  an answer that refuses this e-mail for good (550 to 554): it may be about the member or about us
     * @param  bool  $unusable  the address cannot be used (empty, or refused as a bad mailbox): the times move on, nothing pauses
     */
    public function __construct(public readonly string $errorClass, public readonly int $smtpCode, public readonly bool $unusable, public readonly bool $forGood = false)
    {
        parent::__construct('A saved-search e-mail could not be sent.');
    }
}
