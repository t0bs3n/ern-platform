<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Support\Carbon;

/** Helpers for the tests of the teaching lines on the admin overview (R3-25). Every person and title is invented. */
trait MakesTeachingOverview
{
    use MakesProgram;

    /** The seven texts of the lines, as pieces that appear in each line. */
    private const LINE_PIECES = [
        'A speaker withdrew permission for a recording',
        'for an answer',
        'Materials for the lecture on',
        'Changes from a speaker wait for review',
        'The autumn program has changes that are not public',
        'has no speaker',
        'signed permissions yet',
    ];

    protected function fixTime(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        $this->makeTeam();
    }

    private function unit(array $values = []): TeachingUnit
    {
        $unit = TeachingUnit::factory()->create();
        $unit->forceFill($values + ['permissions_at' => now()->subDays(60)])->save();

        return $unit;
    }

    private function proposal(array $values = []): LectureProposal
    {
        return LectureProposal::factory()->create($values + ['name' => 'Zora Invented', 'title' => 'A secret invented title']);
    }

    /** A lecture of a series, starting the given number of hours from now. */
    private function lectureIn(LectureSeries $series, int $number, int $hours, ?LectureProposal $proposal = null): SeriesLecture
    {
        return SeriesLecture::factory()->create([
            'lecture_series_id' => $series->id, 'number' => $number, 'topic' => 'Invented topic '.$number,
            'starts_at' => now()->addHours($hours)->format('Y-m-d H:i:s'), 'proposal_id' => $proposal?->id,
        ]);
    }

    /** One case for every line. */
    private function everyLine(): void
    {
        $this->unit(['permission_recording' => false, 'permission_withdrawn_at' => now()->subDay()]);
        $this->unit(['permissions_at' => null]);
        $this->proposal(['step' => 0]);
        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        $this->lectureIn($series, 1, 24 * 5, $this->proposal(['step' => 3]));
        $this->lectureIn($series, 2, 24 * 40);
        $this->proposal(['step' => 4, 'materials_sent_at' => now()->subHour(), 'mat_reading' => 'Invented', 'mat_reading_at' => now()->subHours(2)]);
    }

    private function overview(User $user)
    {
        return $this->actingAs($user)->get('/admin');
    }
}
