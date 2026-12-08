<?php

namespace App\Teaching;

/**
 * The class plans of the teacher guide (R3-08), written as the mockup's `planFor` in `js/27-talk.js`.
 *
 * A plan is `before` (what students do first, a list of sentences) and `rows` (minutes and what happens).
 * Short recordings (20 minutes or less) are watched in class. For longer ones the 45-minute plan asks students
 * to watch before class. Where a computed row would come to zero minutes or fewer (a recording of about an hour
 * or more in the 60- and 90-minute plans), that length uses the "watch before class" plan of the 45-minute
 * version, so the plan never shows a row of zero or negative minutes.
 */
final class ClassPlan
{
    public const LENGTHS = ['45', '60', '90'];

    public const DEFAULT_LENGTH = '60';

    private const READ = 'Students read the essential readings and prepare two questions';

    /** An unknown or missing value gives the default length. */
    public static function length(mixed $value): string
    {
        return is_string($value) && in_array($value, self::LENGTHS, true) ? $value : self::DEFAULT_LENGTH;
    }

    /**
     * @return array{before: list<string>, rows: list<array{0: string, 1: string}>}
     */
    public static function for(string $length, int $recordingMinutes): array
    {
        $length = self::length($length);
        $rec = $recordingMinutes;
        if ($rec <= 0) {
            return self::watchBefore(0);
        }

        if ($rec <= 20) {
            $rows = match ($length) {
                '45' => [['5 min', 'Open with one prepared question'], [$rec.' min', 'Watch the lecture'], [(35 - $rec).' min', 'Discuss two seminar questions'], ['5 min', 'Students note one idea for their reflection']],
                '60' => [['10 min', 'Open with the two prepared questions'], [$rec.' min', 'Watch the lecture'], [(40 - $rec).' min', 'Discuss the seminar questions in groups'], ['10 min', 'Students start the reflection note']],
                default => [['10 min', 'Open with the two prepared questions'], [$rec.' min', 'Watch the lecture'], [(40 - $rec).' min', 'Discuss the seminar questions in groups'], ['30 min', 'Run the activity'], ['10 min', 'Students start the reflection note']],
            };

            return ['before' => [self::READ], 'rows' => $rows];
        }

        if ($length === '60' && 60 - $rec > 0) {
            return ['before' => [self::READ], 'rows' => [[$rec.' min', 'Watch the full lecture'], [(60 - $rec).' min', 'Discuss the seminar questions']]];
        }
        if ($length === '90' && 65 - $rec > 0) {
            return ['before' => [self::READ], 'rows' => [['5 min', 'Open with one prepared question'], [$rec.' min', 'Watch the full lecture'], [(65 - $rec).' min', 'Discuss the seminar questions in groups'], ['15 min', 'Run the activity'], ['5 min', 'Students start the reflection note']]];
        }

        return self::watchBefore($rec);
    }

    /**
     * The 45-minute plan: students watch before class. Also the fallback for very long recordings.
     *
     * @return array{before: list<string>, rows: list<array{0: string, 1: string}>}
     */
    private static function watchBefore(int $rec): array
    {
        return [
            'before' => [$rec > 0 ? 'Students watch the full lecture ('.$rec.' minutes)' : 'Students watch the full lecture', 'Students note two questions to bring'],
            'rows' => [['5 min', 'Collect the questions students bring'], ['25 min', 'Discuss the seminar questions'], ['15 min', 'A short version of the activity']],
        ];
    }
}
