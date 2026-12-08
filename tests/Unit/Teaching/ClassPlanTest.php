<?php

namespace Tests\Unit\Teaching;

use App\Teaching\ClassPlan;
use PHPUnit\Framework\TestCase;

/** R3-08: the plans equal the rows of the mockup's `planFor`. */
class ClassPlanTest extends TestCase
{
    private const READ = 'Students read the essential readings and prepare two questions';

    public function test_a_fifteen_minute_recording_gives_the_mockup_rows(): void
    {
        $this->assertSame(['before' => [self::READ], 'rows' => [['5 min', 'Open with one prepared question'], ['15 min', 'Watch the lecture'], ['20 min', 'Discuss two seminar questions'], ['5 min', 'Students note one idea for their reflection']]], ClassPlan::for('45', 15));
        $this->assertSame([['10 min', 'Open with the two prepared questions'], ['15 min', 'Watch the lecture'], ['25 min', 'Discuss the seminar questions in groups'], ['10 min', 'Students start the reflection note']], ClassPlan::for('60', 15)['rows']);
        $this->assertSame([['10 min', 'Open with the two prepared questions'], ['15 min', 'Watch the lecture'], ['25 min', 'Discuss the seminar questions in groups'], ['30 min', 'Run the activity'], ['10 min', 'Students start the reflection note']], ClassPlan::for('90', 15)['rows']);
    }

    public function test_a_forty_five_minute_recording_gives_the_mockup_rows(): void
    {
        $this->assertSame(['before' => ['Students watch the full lecture (45 minutes)', 'Students note two questions to bring'], 'rows' => [['5 min', 'Collect the questions students bring'], ['25 min', 'Discuss the seminar questions'], ['15 min', 'A short version of the activity']]], ClassPlan::for('45', 45));
        $this->assertSame(['before' => [self::READ], 'rows' => [['45 min', 'Watch the full lecture'], ['15 min', 'Discuss the seminar questions']]], ClassPlan::for('60', 45));
        $this->assertSame(['before' => [self::READ], 'rows' => [['5 min', 'Open with one prepared question'], ['45 min', 'Watch the full lecture'], ['20 min', 'Discuss the seminar questions in groups'], ['15 min', 'Run the activity'], ['5 min', 'Students start the reflection note']]], ClassPlan::for('90', 45));
    }

    public function test_a_ninety_minute_recording_falls_back_to_watching_before_class(): void
    {
        $fallback = ClassPlan::for('45', 90);
        $this->assertSame('Students watch the full lecture (90 minutes)', $fallback['before'][0]);
        $this->assertSame($fallback, ClassPlan::for('60', 90));
        $this->assertSame($fallback, ClassPlan::for('90', 90));
    }

    public function test_no_row_ever_comes_to_zero_or_less(): void
    {
        foreach (ClassPlan::LENGTHS as $length) {
            foreach (range(1, 200) as $rec) {
                foreach (ClassPlan::for($length, $rec)['rows'] as [$when]) {
                    $this->assertGreaterThan(0, (int) $when, "length $length, recording $rec");
                }
            }
        }
    }

    public function test_the_edges(): void
    {
        $this->assertSame('1 min', ClassPlan::for('60', 59)['rows'][1][0]);
        $this->assertSame(ClassPlan::for('45', 60), ClassPlan::for('60', 60));
        $this->assertSame('1 min', ClassPlan::for('90', 64)['rows'][2][0]);
        $this->assertSame(ClassPlan::for('45', 65), ClassPlan::for('90', 65));
        $this->assertSame('Students watch the full lecture', ClassPlan::for('60', 0)['before'][0]);
    }

    public function test_an_unknown_length_gives_sixty(): void
    {
        $this->assertSame('60', ClassPlan::length('120'));
        $this->assertSame('60', ClassPlan::length(['45']));
        $this->assertSame('60', ClassPlan::length(null));
        $this->assertSame('45', ClassPlan::length('45'));
        $this->assertSame(ClassPlan::for('60', 15), ClassPlan::for('x', 15));
    }
}
