<?php

namespace Tests\Unit;

use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Teaching\LectureStage;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** R3-12: the boundaries of the stages of a lecture. Nothing here touches the database. */
class LectureStageTest extends TestCase
{
    private function lecture(): SeriesLecture
    {
        $lecture = new SeriesLecture;
        $lecture->forceFill(['minutes' => 45, 'starts_at' => CarbonImmutable::parse('2027-09-08 14:00:00', 'UTC')]);

        return $lecture;
    }

    private function unit(string $status): TeachingUnit
    {
        $unit = new TeachingUnit;
        $unit->forceFill(['status' => $status]);

        return $unit;
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'UTC');
    }

    public function test_one_second_before_the_start_is_upcoming(): void
    {
        $this->assertSame(LectureStage::UPCOMING, LectureStage::of($this->lecture(), null, $this->at('2027-09-08 13:59:59')));
    }

    public function test_the_start_is_live(): void
    {
        $this->assertSame(LectureStage::LIVE, LectureStage::of($this->lecture(), null, $this->at('2027-09-08 14:00:00')));
    }

    public function test_live_lasts_until_minutes_plus_30_minus_one_second(): void
    {
        // 45 + 30 = 75 minutes after 14:00 is 15:15.
        $this->assertSame(LectureStage::LIVE, LectureStage::of($this->lecture(), null, $this->at('2027-09-08 15:14:59')));
    }

    public function test_minutes_plus_30_is_after(): void
    {
        $this->assertSame(LectureStage::AFTER, LectureStage::of($this->lecture(), null, $this->at('2027-09-08 15:15:00')));
    }

    public function test_after_with_a_unit_at_recording_or_ready(): void
    {
        $now = $this->at('2027-09-09 10:00:00');

        $this->assertSame(LectureStage::RECORDING, LectureStage::of($this->lecture(), $this->unit(TeachingUnit::RECORDING), $now));
        $this->assertSame(LectureStage::UNIT, LectureStage::of($this->lecture(), $this->unit(TeachingUnit::READY), $now));
    }

    public function test_a_unit_does_not_change_the_stages_before_the_end(): void
    {
        $unit = $this->unit(TeachingUnit::READY);

        $this->assertSame(LectureStage::UPCOMING, LectureStage::of($this->lecture(), $unit, $this->at('2027-09-08 13:00:00')));
        $this->assertSame(LectureStage::LIVE, LectureStage::of($this->lecture(), $unit, $this->at('2027-09-08 14:30:00')));
    }

    public function test_the_live_end_of_the_model_is_start_plus_minutes_plus_30(): void
    {
        $this->assertSame('2027-09-08 15:15:00', $this->lecture()->liveUntil()->format('Y-m-d H:i:s'));
    }
}
