<?php

namespace App\Members;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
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
     * True when the whole e-mail was handed over and only the answer to it is missing (R1-86): the server most likely sends it. Trying
     * again would give the same person the same e-mail again and again. The record of the conversation is read here only, never kept.
     */
    public static function handedOver(Throwable $e): bool
    {
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            if ($next instanceof TransportExceptionInterface && self::code($next) === 0 && ! str_contains($next->getMessage(), 'Unable to write')
                && preg_match('/> \\.\s*$/D', $next->getDebug()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True only when the server clearly refused this recipient's address: SMTP 550, 551 or 553 together with an enhanced status
     * code 5.1.x (bad mailbox or address) or 5.2.1 (mailbox switched off). 5.1.0, 5.1.7 and 5.1.8 can be about the
     * sender's address, so they do not count. The message is read here for the classification only.
     */
    public static function refusesRecipient(Throwable $e): bool
    {
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            $code = $next->getCode();
            if (is_int($code) && in_array($code, [550, 551, 553], true)
                && preg_match('/(?<![\d.])5\.(?:1\.(?![078](?!\d))\d{1,3}|2\.1)(?![\d.])/', $next->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True for an answer that refuses this e-mail for good (550 to 554). It may be about the member ("550 No such user") or
     * about us (a block of the hosting, a policy): the caller has to tell the two apart by what happens to the next member.
     * Sign-in errors (530, 535), other codes and connection errors are never about one member.
     */
    public static function refusesForGood(Throwable $e): bool
    {
        $code = self::code($e);

        return $code >= 550 && $code <= 554;
    }
}
