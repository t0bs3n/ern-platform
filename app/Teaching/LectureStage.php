<?php

namespace App\Teaching;

use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use Carbon\CarbonInterface;

/**
 * The state of a lecture of the autumn series (R3-12). One place for the rule, used by the list and by the
 * lecture page. Before the start: upcoming. From the start until the length plus 30 minutes: live. After that
 * the linked unit decides: a public unit at "recording" shows the recording, at "ready" the unit. Without a
 * public unit the lecture is simply after (the page says the recording appears soon).
 */
final class LectureStage
{
    public const UPCOMING = 'upcoming';

    public const LIVE = 'live';

    public const AFTER = 'after';

    public const RECORDING = 'recording';

    public const UNIT = 'unit';

    /** @param  ?TeachingUnit  $publicUnit  Only a unit that passed `TeachingUnit::public()` and `isPublic()`, else null. */
    public static function of(SeriesLecture $lecture, ?TeachingUnit $publicUnit, CarbonInterface $now): string
    {
        if ($now->lt($lecture->starts_at)) {
            return self::UPCOMING;
        }
        if ($now->lt($lecture->liveUntil())) {
            return self::LIVE;
        }
        if ($publicUnit === null) {
            return self::AFTER;
        }

        return $publicUnit->status === TeachingUnit::READY ? self::UNIT : self::RECORDING;
    }
}
