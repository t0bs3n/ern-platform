<?php

namespace App\Conference;

use RuntimeException;

/**
 * A rule of the contact change or the new link found under the row lock (R5-13). The message goes to one field of the page.
 * `$abort` is set when the page must answer with that status instead (403 for a role or an own submission found inside the lock,
 * 404 for a draft or a row that is gone).
 */
final class SubmissionContactRefused extends RuntimeException
{
    public function __construct(public readonly string $field, string $message, public readonly ?int $abort = null)
    {
        parent::__construct($message);
    }
}
