<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a proposal (R3-18), for spam. Only at step 0 without an outcome, or after "Declined" or "Withdrawn". The
 * row goes in one transaction (feedback goes with it; lecture dates and teaching units stay, without the link),
 * the files after the commit. The log keeps the id only. R3-26 reuses `remove()`.
 */
final class ProposalDeleter
{
    public const NOT_ALLOWED = 'This proposal cannot be deleted at this step.';

    public static function canDelete(LectureProposal $proposal): bool
    {
        $outcome = $proposal->outcome;

        return ($outcome === null && (int) $proposal->step === 0) || in_array($outcome, ['declined', 'withdrawn'], true);
    }

    /** Whether a lecture date or a teaching unit points to the proposal (the confirmation page says so). */
    public static function hasLinks(LectureProposal $proposal): bool
    {
        return SeriesLecture::query()->where('proposal_id', $proposal->id)->orWhere('public_proposal_id', $proposal->id)->exists()
            || TeachingUnit::query()->where('lecture_proposal_id', $proposal->id)->exists();
    }

    public static function delete(int $id, mixed $atStep, mixed $atOutcome, ?int $actor): void
    {
        DB::transaction(function () use ($id, $atStep, $atOutcome, $actor): void {
            $row = ProposalWorkflow::lockSeen($id, $atStep, $atOutcome);
            if (! self::canDelete($row)) {
                throw new ProposalRefused('proposal', self::NOT_ALLOWED);
            }
            $row->delete();
            TeachingLog::write(TeachingLog::PROPOSAL_DELETED, $actor, proposal: $id);
        });

        // After the commit, so that no file goes for a deletion that was rolled back.
        ProposalFiles::deleteFolder($id);
    }
}
