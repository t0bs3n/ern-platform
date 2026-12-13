<?php

namespace App\Conference;

use App\Models\Submission;

/**
 * The review status of a submission (R5-07). It is worked out from the reviews, never chosen by a person: "Received" when no
 * reviewer has been asked, "In review" while an asked reviewer has not finished, "Reviews complete" when every asked reviewer
 * has finished. A handed-back place (a conflict) and a free place count for neither. R5-08 adds the counts `open_reviews_count`
 * and `done_reviews_count` to the query; until then they are not set and count as 0.
 */
final class ReviewStatus
{
    public const RECEIVED = 'received';

    public const IN_REVIEW = 'in-review';

    public const COMPLETE = 'complete';

    public const LABELS = [
        self::RECEIVED => 'Received',
        self::IN_REVIEW => 'In review',
        self::COMPLETE => 'Reviews complete',
    ];

    /** @param  int  $open  open reviews that have a reviewer; @param  int  $done  finished reviews */
    public static function of(int $open, int $done): string
    {
        if ($open > 0) {
            return self::IN_REVIEW;
        }

        return $done > 0 ? self::COMPLETE : self::RECEIVED;
    }

    public static function forSubmission(Submission $submission): string
    {
        return self::of(self::count($submission, 'open_reviews_count'), self::count($submission, 'done_reviews_count'));
    }

    /** "None yet" or "1 of 2 done". */
    public static function reviewersText(int $open, int $done): string
    {
        return $open + $done === 0 ? 'None yet' : $done.' of '.($open + $done).' done';
    }

    public static function reviewersOf(Submission $submission): string
    {
        return self::reviewersText(self::count($submission, 'open_reviews_count'), self::count($submission, 'done_reviews_count'));
    }

    private static function count(Submission $submission, string $alias): int
    {
        return (int) ($submission->getAttribute($alias) ?? 0);
    }
}
