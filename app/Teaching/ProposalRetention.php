<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which proposals are due for deletion (R3-26, `docs/DECISIONS.md` question 4, answered 2026-12-07). One query for the
 * selection and for the check under the lock. All times are UTC, a month is a calendar month, and "due" means the
 * date is on or before the limit.
 *
 * 1. Withdrawn, declined, canceled: 90 days after the outcome.
 * 2. Deferred: 18 months after the outcome (reopening clears the outcome).
 * 3. Needs changes, never revised: 12 months after the outcome (a revision clears the outcome).
 * 4. No outcome, still Proposed, Under review or Selected: 12 months after the last change of step.
 * 5. No outcome, Scheduled or later, with a lecture date: 12 months after the lecture.
 * 6. No outcome, Scheduled or later, no lecture date: 12 months after the last change of step, and only when no
 *    activity time (permissions, slides, materials) is newer than the limit and no teaching unit links to the
 *    proposal. This rule comes from docs/DATA_MODEL.md, not from the wording of question 4. Tobi to confirm.
 *
 * Rules 4 to 6 (no outcome): a lecture ahead on the published program that names the proposal keeps it.
 */
final class ProposalRetention
{
    /** Times of speaker or team activity. Rule 6 deletes only when each one is empty or old enough. */
    private const ACTIVITY_COLUMNS = [
        'permissions_at', 'permission_withdrawn_at', 'slides_uploaded_at', 'materials_changed_at',
        'materials_sent_at', 'materials_accepted_at', 'mat_reading_at', 'mat_questions_at', 'mat_activity_at',
    ];

    /** @return Builder<LectureProposal> */
    public static function due(CarbonInterface $now): Builder
    {
        $now = $now->copy()->utc();
        $fmt = fn (CarbonInterface $t): string => $t->format('Y-m-d H:i:s');
        $short = $fmt($now->copy()->subDays(90));
        $deferred = $fmt($now->copy()->subMonthsNoOverflow(18));
        $year = $fmt($now->copy()->subMonthsNoOverflow(12));
        $changed = 'coalesce(lecture_proposals.step_changed_at, lecture_proposals.created_at)';
        // Rules 4 to 6 (no outcome): a published lecture ahead that names the proposal keeps it.
        $notAhead = fn (Builder $r) => $r->whereNotExists(fn ($l) => $l->selectRaw('1')->from('series_lectures')
            ->whereColumn('series_lectures.public_proposal_id', 'lecture_proposals.id')
            ->where('series_lectures.starts_at', '>', $now->format('Y-m-d H:i:s')));

        return LectureProposal::query()->where(function (Builder $q) use ($short, $deferred, $year, $changed, $notAhead): void {
            $q->where(fn ($r) => $r->whereIn('outcome', ['withdrawn', 'declined', 'canceled'])->where('outcome_at', '<=', $short))
                ->orWhere(fn ($r) => $r->where('outcome', 'deferred')->where('outcome_at', '<=', $deferred))
                ->orWhere(fn ($r) => $r->where('outcome', 'needs_changes')->where('outcome_at', '<=', $year))
                ->orWhere(fn ($r) => $r->whereNull('outcome')->where('step', '<=', 2)->whereRaw("$changed <= ?", [$year])
                    ->tap($notAhead))
                ->orWhere(fn ($r) => $r->whereNull('outcome')->where('step', '>=', 3)
                    ->whereExists(fn ($l) => $l->selectRaw('1')->from('series_lectures')
                        ->whereColumn('series_lectures.proposal_id', 'lecture_proposals.id')
                        ->where('series_lectures.starts_at', '<=', $year))
                    ->tap($notAhead))
                ->orWhere(function (Builder $r) use ($year, $changed, $notAhead): void {
                    $r->whereNull('outcome')->where('step', '>=', 3)
                        ->whereNotExists(fn ($l) => $l->selectRaw('1')->from('series_lectures')
                            ->whereColumn('series_lectures.proposal_id', 'lecture_proposals.id'))
                        ->whereNotExists(fn ($l) => $l->selectRaw('1')->from('teaching_units')
                            ->whereColumn('teaching_units.lecture_proposal_id', 'lecture_proposals.id'))
                        ->whereRaw("$changed <= ?", [$year])
                        ->tap($notAhead);
                    foreach (self::ACTIVITY_COLUMNS as $column) {
                        $r->where(fn ($q) => $q->whereNull($column)->orWhere($column, '<=', $year));
                    }
                });
        });
    }
}
