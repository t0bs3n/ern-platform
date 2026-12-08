<?php

namespace App\Teaching;

/** Times in a recording, as the editor writes and reads them. */
final class Time
{
    /** Minutes and seconds as in the mockup: 75 minutes 30 seconds is "75:30", minutes never wrap into hours. */
    public static function mmss(int $seconds): string
    {
        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /** "m:ss" below one hour, "h:mm:ss" from one hour. */
    public static function clock(int $seconds): string
    {
        if ($seconds < 3600) {
            return self::mmss($seconds);
        }

        return intdiv($seconds, 3600).':'.str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /** The hours, minutes and seconds of a "m:ss" or "h:mm:ss" time that was already matched by a pattern. */
    public static function seconds(string $hoursOrMinutes, string $minutesOrSeconds, ?string $seconds = null): int
    {
        if ($seconds === null) {
            return (int) $hoursOrMinutes * 60 + (int) $minutesOrSeconds;
        }

        return (int) $hoursOrMinutes * 3600 + (int) $minutesOrSeconds * 60 + (int) $seconds;
    }
}
