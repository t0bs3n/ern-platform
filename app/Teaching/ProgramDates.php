<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The dates of the draft program (R3-21). A proposal enters the draft program when it has a lecture date:
 * `series_lectures.proposal_id` (unique). Nothing here is public. The public copy (`public_*`) is written only by
 * ProgramPlan::publish(), with one exception, decided on 8 December 2026 in the safe direction: when a speaker
 * withdraws or a lecture is canceled, the public copy of that lecture goes at once (clearPublic()).
 *
 * Lock order everywhere: the proposal first, then its lectures in the order of their ids. The publication locks the
 * series, then the listed proposals (by id), then the lectures (by id), so it follows the same order. It also retries
 * once or twice if InnoDB still picks it as a deadlock victim.
 * Log lines hold the year, the number of the lecture and fixed words, never a title or a name.
 */
final class ProgramDates
{
    /** The outcomes that take a listed lecture out of the public program at once. */
    public const CLEARS_PUBLIC = ['withdrawn', 'canceled'];

    public const CHANGED = 'Date changed in the draft program.';

    public const CLEARED = 'The date is cleared in the draft program.';

    public const SAME = 'Nothing changed: the date is the same.';

    public const TAKEN = 'This date is taken by another lecture.';

    public const BAD = 'Choose a date from the list.';

    public const PAST = 'Choose a date that lies ahead.';

    public const STARTED = 'The lecture has taken place. Its date cannot change.';

    public const TOO_EARLY = 'Choose a date once the proposal is scheduled.';

    public const SCHEDULED = ' It is in the draft program now, not public yet.';

    public const NO_FREE_DATE = ' No date is free in its series. Choose one below.';

    public const FREED = ' The date is free again. The public program changes when you publish it.';

    public const FREED_AND_PUBLIC = ' The date is free again. The lecture is removed from the public program.';

    /**
     * The future lectures of every series, grouped by series (a deferred proposal keeps the series of its old year,
     * a hand-added one has none), plus the proposal's own lecture. Each entry: the lecture, its label and whether
     * another proposal has it.
     *
     * @return Collection<int, array{series: LectureSeries, lectures: list<array{lecture: SeriesLecture, label: string, taken: bool}>}>
     */
    public static function options(?int $currentLectureId, int $proposalId, CarbonInterface $now): Collection
    {
        $lectures = SeriesLecture::query()->with('series')
            ->where(fn ($q) => $q->ahead($now)->orWhere('id', $currentLectureId ?? 0))
            ->orderBy('starts_at')->orderBy('id')->get();

        return $lectures->groupBy('lecture_series_id')
            ->map(fn (Collection $group) => [
                'series' => $group->first()->series,
                'lectures' => $group->map(fn (SeriesLecture $lecture) => [
                    'lecture' => $lecture,
                    'label' => $lecture->startsLocal()->format('j F Y').' · Lecture '.$lecture->number,
                    'taken' => $lecture->proposal_id !== null && (int) $lecture->proposal_id !== $proposalId,
                ])->values()->all(),
            ])
            ->sortByDesc(fn (array $g) => $g['series']->year)->values();
    }

    /**
     * Moving to "Scheduled" (called inside ProposalWorkflow::next() on the locked proposal): the earliest free future
     * lecture of the proposal's own series. Returns false when there is none (the proposal is scheduled without a date).
     */
    public static function takeFirstFree(LectureProposal $locked, ?int $actorId, CarbonInterface $now): bool
    {
        if ($locked->lecture_series_id === null) {
            return false;
        }
        if (SeriesLecture::query()->where('proposal_id', $locked->id)->exists()) {
            return true;
        }
        $candidates = SeriesLecture::query()->where('lecture_series_id', $locked->lecture_series_id)
            ->ahead($now)->whereNull('proposal_id')
            ->orderBy('id')->lockForUpdate()->get()
            ->sortBy([['starts_at', 'asc'], ['id', 'asc']])->values();
        foreach ($candidates as $lecture) {
            if (self::claim($lecture->id, $locked->id)) {
                self::log($locked->id, $lecture, $actorId);

                return true;
            }
        }

        return false;
    }

    /**
     * The date from the proposal page (the select "Date"). One transaction: the proposal is locked and compared with
     * what the page showed (step and outcome), the lectures are locked, the rules are checked again. Returns the message.
     *
     * @throws ProposalRefused
     */
    public static function change(int $proposalId, mixed $atStep, mixed $atOutcome, ?int $lectureId, ?int $seenLectureId, ?int $actorId, CarbonInterface $now): string
    {
        return DB::transaction(function () use ($proposalId, $atStep, $atOutcome, $lectureId, $seenLectureId, $actorId, $now): string {
            $row = ProposalWorkflow::lockSeen($proposalId, $atStep, $atOutcome);
            if ($row->outcome !== null || (int) $row->step < 3) {
                throw new ProposalRefused('lecture_id', self::TOO_EARLY);
            }
            $currentId = SeriesLecture::query()->where('proposal_id', $row->id)->value('id');
            $currentId = $currentId === null ? null : (int) $currentId;
            if ($currentId !== $seenLectureId) {
                throw new ProposalRefused('proposal', ProposalWorkflow::STALE);
            }

            $locked = SeriesLecture::query()->with('series')
                ->whereIn('id', array_values(array_filter([$currentId, $lectureId])))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $current = $currentId === null ? null : $locked->get($currentId);
            if ($currentId !== null && ($current === null || (int) $current->proposal_id !== $row->id)) {
                throw new ProposalRefused('proposal', ProposalWorkflow::STALE);
            }
            if ($current !== null && $current->hasStarted($now)) {
                throw new ProposalRefused('lecture_id', self::STARTED);
            }
            if ($lectureId === $currentId) {
                return self::SAME;
            }
            $target = null;
            if ($lectureId !== null) {
                $target = $locked->get($lectureId) ?? throw new ProposalRefused('lecture_id', self::BAD);
                if ($target->hasStarted($now)) {
                    throw new ProposalRefused('lecture_id', self::PAST);
                }
                if ($target->proposal_id !== null) {
                    throw new ProposalRefused('lecture_id', self::TAKEN);
                }
            }

            if ($current !== null) {
                self::release($current->id, $row->id);
            }
            self::restartClock($row->id);
            if ($target === null) {
                TeachingLog::write(TeachingLog::DATE, $actorId, proposal: $row->id, detail: 'cleared');

                return self::CLEARED;
            }
            if (! self::claim($target->id, $row->id)) {
                throw new ProposalRefused('lecture_id', self::TAKEN);
            }
            self::log($row->id, $target, $actorId);

            return self::CHANGED;
        });
    }

    /**
     * Frees the draft date of a locked proposal (step back from "Scheduled", every outcome). Returns whether it had one.
     * Past lectures keep their draft link, as they keep their public copy.
     */
    /**
     * Locks, in one statement and by id, every lecture that names the proposal as draft or public speaker. Call it under
     * the proposal lock before free() and clearPublic(), so two changes never lock the same lectures in opposite order.
     */
    public static function lockLecturesOf(LectureProposal $locked): void
    {
        SeriesLecture::query()
            ->where(fn ($q) => $q->where('proposal_id', $locked->id)->orWhere('public_proposal_id', $locked->id))
            ->orderBy('id')->lockForUpdate()->get();
    }

    public static function free(LectureProposal $locked, ?int $actorId, CarbonInterface $now): bool
    {
        $lecture = SeriesLecture::query()->where('proposal_id', $locked->id)->ahead($now)->lockForUpdate()->first();
        if ($lecture === null) {
            return false;
        }
        self::release($lecture->id, $locked->id);
        self::restartClock($locked->id);
        TeachingLog::write(TeachingLog::DATE, $actorId, proposal: $locked->id, detail: 'cleared');

        return true;
    }

    /**
     * Withdrawn or Canceled (R3-21, decided by Claude on 8 December 2026 in the safe direction, Tobi to confirm): the
     * public copy of the lecture that lists this proposal goes at once, inside the same change, without waiting for
     * "Publish the program". Only lectures that lie ahead; a past lecture keeps its copy (also when the proposal is deleted later, R3-26). Returns whether one was cleared.
     */
    public static function clearPublic(LectureProposal $locked, ?int $actorId, CarbonInterface $now): bool
    {
        $lectures = SeriesLecture::query()->with('series')->where('public_proposal_id', $locked->id)->ahead($now)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($lectures as $lecture) {
            SeriesLecture::query()->whereKey($lecture->id)->where('public_proposal_id', $locked->id)->update([
                'public_title' => null, 'public_speaker' => null, 'public_description' => null, 'public_level' => null,
                'public_proposal_id' => null, 'updated_at' => now(),
            ]);
            TeachingLog::write(TeachingLog::DATE, $actorId, proposal: $locked->id, detail: 'public cleared');
        }

        return $lectures->isNotEmpty();
    }

    /** Takes a free date with a conditional update, so two teams cannot take one date. */
    private static function claim(int $lectureId, int $proposalId): bool
    {
        try {
            return SeriesLecture::query()->whereKey($lectureId)->whereNull('proposal_id')->update(['proposal_id' => $proposalId, 'updated_at' => now()]) === 1;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** A changed or freed date restarts the retention clock (R3-26). Called under the proposal lock. */
    private static function restartClock(int $proposalId): void
    {
        LectureProposal::query()->whereKey($proposalId)->update(['step_changed_at' => now()]);
    }

    private static function release(int $lectureId, int $proposalId): void
    {
        SeriesLecture::query()->whereKey($lectureId)->where('proposal_id', $proposalId)->update(['proposal_id' => null, 'updated_at' => now()]);
    }

    private static function log(int $proposalId, SeriesLecture $lecture, ?int $actorId): void
    {
        $lecture->loadMissing('series');
        TeachingLog::write(TeachingLog::DATE, $actorId, proposal: $proposalId, detail: $lecture->series->year.' lecture '.$lecture->number);
    }
}
