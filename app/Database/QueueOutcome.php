<?php

namespace App\Database;

/** What a press in the queue did (R2-17): a message for the Database Lead, or errors for the check page. */
final class QueueOutcome
{
    /**
     * @param  array<string, list<string>>|null  $errors  Set when the article must be checked and corrected first.
     * @param  array<string, mixed>  $fields  The values to show again on the check page.
     */
    public function __construct(
        public readonly string $message,
        public readonly ?array $errors = null,
        public readonly array $fields = [],
    ) {}
}
