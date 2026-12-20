<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use Carbon\CarbonImmutable;

/**
 * The keeping rules for submissions (R5-18, question 4 of release 5, docs/DATA_MODEL.md "Retention (release 5, question 4)").
 * One place for the rule, used for the list of the daily job and again under the row lock. "Due" means on or before the limit.
 * Conference values are always the current ones of the conference row. The times of the row itself (`created_at`, `updated_at`,
 * `draft_saved_at`, `submitted_at`) never count.
 *
 * - A draft: 30 days after `submission_deadline_at` (an instant, UTC).
 * - A rejected submission: 90 days after the latest sent rejection (an instant, UTC).
 * - Revisions requested, never revised: 90 days after the end of the due day (`SubmissionRevision::dueOn()`, the later of the two
 *   dates), counted in days in the conference's zone: from the start of day D + 91.
 * - Every other submission (and every case above whose date is missing): 90 days after the end of the conference's last day, the
 *   same way. `end_date` is never empty, so every row has a limit and nothing is kept forever.
 */
final class SubmissionRetention
{
    public const DRAFT_DAYS = 30;

    public const KEEP_DAYS = 90;

    public static function isDue(Submission $row, CarbonImmutable $now): bool
    {
        $conference = $row->conference;
        if (! $conference instanceof Conference) {
            return false;
        }

        if ($row->status === Submission::DRAFT && $conference->submission_deadline_at !== null) {
            return CarbonImmutable::instance($conference->submission_deadline_at)->addDays(self::DRAFT_DAYS)->lessThanOrEqualTo($now);
        }

        if ($row->status === Submission::REJECTED) {
            $sent = SubmissionDecision::query()->where('submission_id', $row->id)->where('result', SubmissionDecision::REJECT)
                ->whereNotNull('sent_at')->max('sent_at');
            if ($sent !== null) {
                return CarbonImmutable::parse($sent, 'UTC')->addDays(self::KEEP_DAYS)->lessThanOrEqualTo($now);
            }
        }

        if ($row->status === Submission::REVISING) {
            $due = SubmissionRevision::dueOn($row);
            if ($due !== null) {
                return self::dayPassed($conference, $due, $now);
            }
        }

        return self::dayPassed($conference, CarbonImmutable::parse($conference->end_date->toDateString()), $now);
    }

    /** Today in the conference's zone is on or after the day 91 days after `$day` (90 full days after the end of `$day`). */
    private static function dayPassed(Conference $conference, CarbonImmutable $day, CarbonImmutable $now): bool
    {
        $today = $now->setTimezone((string) $conference->timezone)->toDateString();

        return $today >= $day->addDays(self::KEEP_DAYS + 1)->toDateString();
    }
}
