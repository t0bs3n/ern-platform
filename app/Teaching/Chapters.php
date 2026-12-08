<?php

namespace App\Teaching;

/**
 * The chapters of a recording (R3-04): one per line, a time and a title. Stored as a list of
 * [seconds, title]. The recording is never cut: chapters only help to jump.
 */
final class Chapters
{
    public const MAX = 30;

    public const TITLE_MAX = 80;

    /**
     * @return list<array{int, string}>
     *
     * @throws TeachingInputException with the message for the field
     */
    public static function parse(?string $text, ?int $minutes): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $filled = array_filter($lines, fn (string $line): bool => trim($line) !== '');
        if (count($filled) > self::MAX) {
            throw new TeachingInputException('At most 30 chapters.');
        }
        if ($minutes === null || $minutes < 1) {
            throw new TeachingInputException('Enter the length in minutes first.');
        }

        $out = [];
        $previous = -1;
        foreach ($filled as $index => $line) {
            $number = $index + 1;
            $line = trim($line);
            if (preg_match('/\A(\d{1,3}):([0-5]\d)\s+(.+)\z/u', $line, $m) === 1) {
                $seconds = Time::seconds($m[1], $m[2]);
            } elseif (preg_match('/\A(\d{1,2}):([0-5]\d):([0-5]\d)\s+(.+)\z/u', $line, $m) === 1) {
                $seconds = Time::seconds($m[1], $m[2], $m[3]);
                $m[3] = $m[4];
            } else {
                throw self::badLine($number);
            }
            $title = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $m[3])));
            if ($title === '') {
                throw self::badLine($number);
            }
            if ($seconds <= $previous) {
                throw new TeachingInputException("Line {$number}: the times must go up from line to line.");
            }
            if ($seconds >= $minutes * 60) {
                throw new TeachingInputException("Line {$number}: this time is after the end of the recording.");
            }
            if (mb_strlen($title) > self::TITLE_MAX) {
                throw new TeachingInputException("Line {$number}: the title is too long. At most 80 characters.");
            }
            $out[] = [$seconds, $title];
            $previous = $seconds;
        }

        return $out;
    }

    /** The lines for the textarea, "m:ss Title". Entries of a wrong shape are left out. */
    public static function format(mixed $chapters): string
    {
        $lines = [];
        foreach (is_array($chapters) ? $chapters : [] as $chapter) {
            if (is_array($chapter) && isset($chapter[0], $chapter[1]) && is_int($chapter[0]) && is_string($chapter[1])) {
                $lines[] = Time::clock($chapter[0]).' '.$chapter[1];
            }
        }

        return implode("\n", $lines);
    }

    /** True for what the parser produces: a list of up to 30 [seconds, title], ascending, inside the length. */
    public static function isValidStored(mixed $chapters, ?int $minutes): bool
    {
        if ($chapters === null || $chapters === []) {
            return true;
        }
        if (! is_array($chapters) || ! array_is_list($chapters) || count($chapters) > self::MAX || $minutes === null || $minutes < 1) {
            return false;
        }
        $previous = -1;
        foreach ($chapters as $chapter) {
            if (! is_array($chapter) || ! array_is_list($chapter) || count($chapter) !== 2 || ! is_int($chapter[0]) || ! is_string($chapter[1])) {
                return false;
            }
            $length = mb_strlen($chapter[1]);
            if ($chapter[0] <= $previous || $chapter[0] >= $minutes * 60 || $length < 1 || $length > self::TITLE_MAX) {
                return false;
            }
            $previous = $chapter[0];
        }

        return true;
    }

    private static function badLine(int $number): TeachingInputException
    {
        return new TeachingInputException("Line {$number}: write a time and a title, for example 9:30 Laboratory and field.");
    }
}
