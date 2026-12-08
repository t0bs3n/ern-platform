<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\User;
use App\Teaching\ProgramPlan;

/** Helpers for the tests of the autumn program (R3-21). Series, lectures and people are invented. */
trait MakesProgram
{
    private User $team;

    private function makeTeam(): void
    {
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    /** A series with lectures 1..n, one week apart, far in the future (so they all lie ahead). */
    private function seriesWithLectures(int $year = 2031, int $count = 3, bool $published = true): LectureSeries
    {
        $series = $published ? LectureSeries::factory()->published()->create(['year' => $year]) : LectureSeries::factory()->create(['year' => $year]);
        foreach (range(1, $count) as $n) {
            SeriesLecture::factory()->create([
                'lecture_series_id' => $series->id, 'number' => $n,
                'starts_at' => $year.'-09-'.str_pad((string) (3 + 7 * $n), 2, '0', STR_PAD_LEFT).' 14:00:00',
                'topic' => 'Invented topic '.$n,
            ]);
        }

        return $series;
    }

    private function lectureOf(LectureSeries $series, int $number): SeriesLecture
    {
        return SeriesLecture::query()->where('lecture_series_id', $series->id)->where('number', $number)->firstOrFail();
    }

    /** A proposal at "Scheduled" in the series, with the lecture as its draft date. */
    private function scheduled(LectureSeries $series, ?int $number = 1, array $attrs = []): LectureProposal
    {
        $proposal = LectureProposal::factory()->create($attrs + ['step' => 3, 'lecture_series_id' => $series->id]);
        if ($number !== null) {
            SeriesLecture::query()->whereKey($this->lectureOf($series, $number)->id)->update(['proposal_id' => $proposal->id]);
        }

        return $proposal;
    }

    private function fingerprint(LectureSeries $series): string
    {
        return ProgramPlan::fingerprint(LectureSeries::findOrFail($series->id), now());
    }

    private function publishProgram(LectureSeries $series, ?string $plan = null)
    {
        return $this->actingAs($this->team)->post('/admin/teaching/program/series/'.$series->id.'/publish-program', ['plan' => $plan ?? $this->fingerprint($series)]);
    }

    private function setDate(LectureProposal $proposal, ?int $lectureId, array $override = [])
    {
        $fresh = $proposal->fresh();
        $current = SeriesLecture::query()->where('proposal_id', $proposal->id)->value('id');

        return $this->actingAs($this->team)->put('/admin/teaching/proposals/'.$proposal->id.'/date', $override + [
            'lecture_id' => $lectureId === null ? '' : (string) $lectureId,
            'at_lecture' => $current === null ? '' : (string) $current,
            'at_step' => (string) $fresh->step, 'at_outcome' => (string) $fresh->outcome,
        ]);
    }

    private function move(LectureProposal $proposal, string $action, array $extra = [])
    {
        $fresh = $proposal->fresh();

        return $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/'.$action, $extra + ['at_step' => (string) $fresh->step, 'at_outcome' => (string) $fresh->outcome]);
    }
}
