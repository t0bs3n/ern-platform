<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The teaching lines of "Needs attention" on the admin overview (R3-25). Read only: nothing is stored, so a line goes
 * when its cause goes. The caller checks `manage-teaching`.
 *
 * No speaker name, title, e-mail address or text reaches a line. The queries select ids, steps, times and counts. The
 * one name is the ERN owner of a proposal (a team member). The program check reads the draft program the way the
 * program page does, but none of it is printed.
 */
final class TeachingAttention
{
    /** How long a withdrawn recording permission stays on the overview. */
    public const WITHDRAWN_DAYS = 30;

    /** Materials are due two weeks before the lecture; the line shows from three weeks before. */
    public const DUE_DAYS = 21;

    private const OWNER = 'Lecture team';

    /**
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    public function lines(CarbonInterface $now): array
    {
        return [
            ...$this->withdrawn($now),
            ...$this->toAnswer(),
            ...$this->materialsDue($now),
            ...$this->changesFromSpeakers(),
            ...$this->programNotPublic($now),
            ...$this->noSpeaker($now),
            ...$this->permissionsMissing(),
        ];
    }

    /**
     * The published series whose draft program differs from the public one in a lecture ahead (the oldest year first),
     * or null. Counted once per request: the overview line and the chip of the sub-navigation both ask. A draft series
     * is skipped, because publishing it is refused.
     */
    public static function seriesToPublish(CarbonInterface $now): ?LectureSeries
    {
        $attributes = request()->attributes;
        if (! $attributes->has('teaching_series_to_publish')) {
            $found = null;
            $candidates = LectureSeries::query()->published()
                ->whereHas('lectures', fn (Builder $q) => $q->ahead($now))
                ->with(['lectures.proposal.owner'])
                ->orderBy('year')->get();
            foreach ($candidates as $series) {
                foreach ($series->lectures as $lecture) {
                    $lecture->setRelation('series', $series);
                }
                if (ProgramPlan::differs($series, $now)) {
                    $found = $series;
                    break;
                }
            }
            $attributes->set('teaching_series_to_publish', $found);
        }

        return $attributes->get('teaching_series_to_publish');
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function withdrawn(CarbonInterface $now): array
    {
        $since = $now->copy()->utc()->subDays(self::WITHDRAWN_DAYS)->format('Y-m-d H:i:s');
        $lines = [];

        $units = TeachingUnit::query()->where('permission_recording', false)->where('permission_withdrawn_at', '>=', $since)
            ->orderByDesc('permission_withdrawn_at')->orderBy('id')->get(['id']);
        foreach ($units as $unit) {
            $lines[] = $this->line('A speaker withdrew permission for a recording', 'Open the unit', route('admin.teaching.units.edit', $unit->id));
        }

        $proposals = LectureProposal::query()->whereNull('outcome')->where('perm_recording', false)->where('permission_withdrawn_at', '>=', $since)
            ->whereNotExists(fn ($q) => $q->select('teaching_units.id')->from('teaching_units')->whereColumn('teaching_units.lecture_proposal_id', 'lecture_proposals.id')->where('teaching_units.permission_recording', false))
            ->orderByDesc('permission_withdrawn_at')->orderBy('id')->get(['id']);
        foreach ($proposals as $proposal) {
            $lines[] = $this->line('A speaker withdrew permission for a recording', 'Open the proposal', route('admin.teaching.proposals.show', $proposal->id));
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function toAnswer(): array
    {
        $n = ProposalQueue::toAnswerCount();
        if ($n === 0) {
            return [];
        }
        $due = LectureSeries::query()->whereNotNull('answer_by')
            ->whereIn('id', LectureProposal::query()->select('lecture_series_id')->whereIn('step', [0, 1])->whereNull('outcome'))
            ->orderBy('answer_by')->first(['id', 'answer_by'])?->answer_by?->format('j F Y');
        $text = ($n === 1 ? '1 proposal waits for an answer' : $n.' proposals wait for an answer').($due !== null ? ', due '.$due : '');

        return [$this->line($text, 'Review', route('admin.teaching.proposals'))];
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function materialsDue(CarbonInterface $now): array
    {
        $limit = $now->copy()->utc()->addDays(self::DUE_DAYS)->format('Y-m-d H:i:s');
        $lectures = SeriesLecture::query()->ahead($now)->where('starts_at', '<=', $limit)
            ->whereHas('proposal', fn (Builder $q) => $q->whereIn('step', [3, 4])->whereNull('outcome')->whereNull('materials_sent_at'))
            ->with(['series:id,timezone', 'proposal:id,owner_id', 'proposal.owner:id,first_name,last_name,membership_ended_at'])
            ->orderBy('starts_at')->orderBy('id')
            ->get(['id', 'lecture_series_id', 'proposal_id', 'starts_at']);

        $lines = [];
        foreach ($lectures as $lecture) {
            $owner = $lecture->proposal?->owner;
            $who = $owner !== null && $owner->membership_ended_at === null ? trim($owner->first_name.' '.$owner->last_name) : '';
            $lines[] = [
                'text' => 'Materials for the lecture on '.$lecture->startsLocal()->format('j F Y').' are due two weeks before the lecture',
                'owner' => $who !== '' ? $who : self::OWNER,
                'action' => 'Open the proposal',
                'url' => route('admin.teaching.proposals.show', $lecture->proposal_id),
            ];
        }

        return $lines;
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function changesFromSpeakers(): array
    {
        // The library's own rule decides, so that this line and the tag in the library never disagree.
        $n = LectureProposal::query()->select([...MaterialsAcceptance::COLUMNS, 'step'])
            ->whereNotNull('materials_sent_at')->whereNull('outcome')
            ->where(fn (Builder $q) => $q->whereNull('materials_accepted_at')->orWhereColumn('materials_sent_at', '>', 'materials_accepted_at'))
            ->where(fn (Builder $q) => $q->where('step', '>=', UnitFromProposal::FIRST_STEP)
                ->orWhereExists(fn ($u) => $u->select('teaching_units.id')->from('teaching_units')->whereColumn('teaching_units.lecture_proposal_id', 'lecture_proposals.id')))
            ->lazyById(200)
            ->filter(fn (LectureProposal $proposal) => MaterialsAcceptance::waiting($proposal))
            ->count();
        if ($n === 0) {
            return [];
        }

        return [$this->line($n === 1 ? 'Changes from a speaker wait for review' : 'Changes from '.$n.' speakers wait for review', 'Review', route('admin.teaching.library'))];
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function programNotPublic(CarbonInterface $now): array
    {
        $series = self::seriesToPublish($now);
        if ($series === null) {
            return [];
        }

        return [$this->line('The autumn program has changes that are not public', 'Preview and publish', route('admin.teaching.program', ['year' => $series->year, 'preview' => 1]))];
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function noSpeaker(CarbonInterface $now): array
    {
        $seriesId = SeriesLecture::query()->ahead($now)->orderBy('starts_at')->orderBy('id')->value('lecture_series_id');
        if ($seriesId === null) {
            return [];
        }
        $n = SeriesLecture::query()->where('lecture_series_id', $seriesId)->ahead($now)
            ->whereDoesntHave('proposal', fn (Builder $q) => $q->where('step', '>=', 3)->whereNull('outcome'))
            ->count();
        if ($n === 0) {
            return [];
        }
        $year = LectureSeries::query()->whereKey($seriesId)->value('year');

        return [$this->line($n === 1 ? '1 lecture of the autumn series has no speaker' : $n.' lectures of the autumn series have no speaker', 'See the program', route('admin.teaching.program', ['year' => $year]))];
    }

    /** @return list<array{text: string, owner: string, action: string, url: string}> */
    private function permissionsMissing(): array
    {
        // Nothing ever recorded. A unit whose permission was withdrawn keeps its date and is covered by the first line.
        $n = TeachingUnit::query()->whereNull('permissions_at')->count();
        if ($n === 0) {
            return [];
        }

        return [$this->line($n === 1 ? 'One teaching unit has no signed permissions yet' : $n.' teaching units have no signed permissions yet', 'Open the library', route('admin.teaching.library'))];
    }

    /** @return array{text: string, owner: string, action: string, url: string} */
    private function line(string $text, string $action, string $url): array
    {
        return ['text' => $text, 'owner' => self::OWNER, 'action' => $action, 'url' => $url];
    }
}
