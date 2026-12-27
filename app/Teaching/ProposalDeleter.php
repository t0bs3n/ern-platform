<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a proposal (R3-18), for spam. Only at step 0 without an outcome, or after "Declined" or "Withdrawn". The
 * row goes in one transaction (feedback goes with it; lecture dates and teaching units stay, without the link),
 * the slides it names after the commit. The log keeps the id only. `remove()` is shared with the deletion by rule (R3-26).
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
        $slides = null;
        DB::transaction(function () use ($id, $atStep, $atOutcome, $actor, &$slides): void {
            $row = ProposalWorkflow::lockSeen($id, $atStep, $atOutcome);
            if (! self::canDelete($row)) {
                throw new ProposalRefused('proposal', self::NOT_ALLOWED);
            }
            $slides = $row->slides_path;
            self::remove($row, $actor, now());
            TeachingLog::write(TeachingLog::PROPOSAL_DELETED, $actor, proposal: $id);
        });

        // After the commit, so that no file goes for a deletion that was rolled back. Only the file this row named: after a restore the
        // folder can hold later slides, and the restore may still be undone (R1-92). Those go after 60 days (deleteLeftover).
        ProposalFiles::deleteOwn($id, $slides);
    }

    /**
     * The part both deletions share, inside the caller's transaction, with the proposal row locked. Lock order:
     * proposal, lectures, unit. A proposal that was listed and stepped back below "Scheduled" can still be named in the
     * public copy of a lecture ahead (only publishing or a withdrawal clears it). Clear it before the row goes, or the
     * foreign key would null the id and leave title, name and text public. Past lectures keep their copy (R3-21 rule).
     * The texts of the speaker (`from_speaker`, R3-24) leave the draft of the linked unit; the rest of the unit stays,
     * with its speaker line and its permission record. Feedback goes with the row (cascade), the slides it names after the commit.
     */
    public static function remove(LectureProposal $locked, ?int $actor, CarbonInterface $now): void
    {
        ProgramDates::lockLecturesOf($locked);
        ProgramDates::clearPublic($locked, $actor, $now);

        $unit = TeachingUnit::query()->where('lecture_proposal_id', $locked->id)->lockForUpdate()->first();
        if ($unit !== null && is_array($unit->draft) && array_key_exists(MaterialsAcceptance::DRAFT_KEY, $unit->draft)) {
            $draft = $unit->draft;
            unset($draft[MaterialsAcceptance::DRAFT_KEY]);
            // Through the model; draft_saved_at and draft_saved_by stay, so an editor's open page stays valid.
            $unit->forceFill(['draft' => $draft])->save();
        }

        $locked->delete();
    }
}
