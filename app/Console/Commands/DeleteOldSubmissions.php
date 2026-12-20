<?php

namespace App\Console\Commands;

use App\Conference\SubmissionDeleter;
use App\Conference\SubmissionRetention;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes old submissions by the rules of question 4 of release 5 (R5-18, see `App\Conference\SubmissionRetention`). The list is
 * made without any personal column. Each submission goes in its own transaction under a lock on its own row (and nothing else, so
 * there is no deadlock with "Submit now", which locks the conference first), and the rule is checked again under the lock. The
 * reviews and decisions go by the database cascade, an abstract made from the submission stays. No record line for a restore is
 * written: the rule depends on stored dates and the clock only, so a restore's own run deletes the same rows again. One
 * `deleted_by_rule` log line holds the count (no actor), only when something was deleted. The output holds counts only, and a
 * failure logs the id and the class of the error, never a text.
 */
#[Signature('ern:delete-old-submissions')]
#[Description('Delete submissions that ran out of their keeping period')]
class DeleteOldSubmissions extends Command
{
    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $deleted = 0;
        $failed = 0;

        $ids = [];
        Submission::query()->select(['id', 'conference_id', 'status'])
            ->with('conference:id,end_date,timezone,submission_deadline_at,revisions_due_on')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$ids, $now): void {
                foreach ($rows as $row) {
                    if (SubmissionRetention::isDue($row, $now)) {
                        $ids[] = (int) $row->id;
                    }
                }
            });

        foreach ($ids as $id) {
            try {
                $gone = DB::transaction(function () use ($id, $now): bool {
                    $locked = Submission::query()->whereKey($id)->lockForUpdate()->first();
                    if ($locked === null) {
                        return false;
                    }
                    // Fresh conference data and a fresh decision: a decision may have been sent or a date moved since the list.
                    $locked->setRelation('conference', Conference::query()->find($locked->conference_id));
                    if (! SubmissionRetention::isDue($locked, $now)) {
                        return false;
                    }
                    SubmissionDeleter::remove($locked);

                    return true;
                });
                if ($gone) {
                    $deleted++;
                }
            } catch (Throwable $e) {
                // Not report($e): a database error would carry the author's texts in its statement.
                Log::warning('Deleting an old submission failed.', ['submission' => $id, 'error' => class_basename($e)]);
                $failed++;
            }
        }

        if ($deleted > 0) {
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::DELETED_BY_RULE, null, $deleted);
        }

        $this->info("Deleted {$deleted} old submission(s).");
        if ($failed > 0) {
            $this->error("{$failed} submission(s) could not be deleted. The technical log names the error.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
