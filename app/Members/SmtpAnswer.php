<?php

namespace App\Members;

use Throwable;

/**
 * How the answer of a mail server is read. One reading for every sender (the e-mail to all members, R8-06, and the saved-search
 * e-mail, R6-08). The message is read only to classify the answer, never stored, logged or printed.
 */
final class SmtpAnswer
{
    /** The answer code of the mail server (0 for a broken connection or anything else). */
    public static function code(Throwable $e): int
    {
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            $code = $next->getCode();
            if (is_int($code) && $code >= 100 && $code <= 599) {
                return $code;
            }
        }

        return 0;
    }

    /**
     * True only when the server refused this recipient's address: SMTP 550, 551 or 553 together with an enhanced status
     * code 5.1.x (bad mailbox or address). Every other answer (policy, 5.7.x, 552, 554, sender rejection, a block of the
     * hosting, a connection error) is not about this member. The message is read here for the classification only.
     */
    public static function refusesRecipient(Throwable $e): bool
    {
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            $code = $next->getCode();
            if (is_int($code) && in_array($code, [550, 551, 553], true) && preg_match('/(?<![\d.])5\.1\.\d{1,3}(?![\d.])/', $next->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }
}
