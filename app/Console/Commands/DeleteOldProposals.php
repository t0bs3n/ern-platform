<?php

namespace App\Console\Commands;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalFiles;
use App\Teaching\ProposalRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes old lecture proposals by the rules of question 4 (R3-26, see `App\Teaching\ProposalRetention`). Each
 * proposal goes in its own transaction, its files after the commit. The unit and the public program copies stay.
 * One `deleted_by_rule` log line with the count, only when something was deleted. The output holds counts only, and
 * a failure logs the id and the class of the error, never a text of the proposal.
 */
#[Signature('ern:delete-old-proposals {--keep-files : Leave the slides for the 60-day clean-up (used by the restore)}')]
#[Description('Delete lecture proposals that ran out of their keeping period')]
class DeleteOldProposals extends Command
{
    public function handle(): int
    {
        $now = now();
        $deleted = 0;
        $failed = 0;

        foreach (ProposalRetention::due($now)->orderBy('id')->pluck('id') as $id) {
            $slides = null;
            try {
                $gone = DB::transaction(function () use ($id, $now, &$slides): bool {
                    $locked = LectureProposal::query()->whereKey($id)->lockForUpdate()->first();
                    // Changed since the list was made (reopened, revised, deleted by hand): not due any more.
                    if ($locked === null || ! ProposalRetention::due($now)->whereKey($id)->exists()) {
                        return false;
                    }
                    $slides = $locked->slides_path;
                    ProposalDeleter::remove($locked, null, $now);

                    return true;
                });
                if ($gone) {
                    $deleted++;
                    // After the commit, so that no file goes for a deletion that was rolled back.
                    $this->option('keep-files') ? ProposalFiles::keepForUndo((int) $id) : ProposalFiles::deleteOwn((int) $id, $slides);
                }
            } catch (Throwable $e) {
                // Not report($e): a database error would carry the speaker's texts in its statement.
                Log::warning('Deleting an old proposal failed.', ['proposal' => (int) $id, 'error' => class_basename($e)]);
                $failed++;
            }
        }

        if ($deleted > 0) {
            TeachingLog::write(TeachingLog::DELETED_BY_RULE, null, detail: (string) $deleted);
        }

        $this->info("Deleted {$deleted} old proposal(s).");
        if ($failed > 0) {
            $this->error("{$failed} proposal(s) could not be deleted. The technical log names the error.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
