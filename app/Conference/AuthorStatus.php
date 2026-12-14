<?php

namespace App\Conference;

use App\Models\Submission;
use InvalidArgumentException;

/**
 * The state of a submission that its author may see (R5-05). It is the one place for this rule. It reads the `status` column and
 * nothing else: never a review, a reviewer or a decision. `status` changes only when a decision is SENT (DATA_MODEL), so a saved,
 * unsent decision cannot change what this returns. R5-16 reuses it on the member's overview and in "Download my data".
 */
final class AuthorStatus
{
    public const REVIEW = 'review';

    public const REVISE = 'revise';

    public const REVISED = 'revised';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const LABELS = [
        self::REVIEW => 'In review',
        self::REVISE => 'Revisions requested',
        self::REVISED => 'Revision received',
        self::ACCEPTED => 'Accepted',
        self::REJECTED => 'Not accepted',
    ];

    private const MAP = [
        Submission::SUBMITTED => self::REVIEW,
        Submission::REVISING => self::REVISE,
        Submission::REVISED => self::REVISED,
        Submission::ACCEPTED => self::ACCEPTED,
        Submission::REJECTED => self::REJECTED,
    ];

    /** The author's state of a submitted abstract. A draft has none: the page of a draft is the form. */
    public static function of(Submission $submission): string
    {
        return self::MAP[(string) $submission->status] ?? throw new InvalidArgumentException('A draft has no status for its author.');
    }

    public static function label(string $state): string
    {
        return self::LABELS[$state];
    }
}
