<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Keeps the times of a program as they were typed (R4-39): the talks of a session stay on the session's day, and a corrected
 * time zone of the conference keeps "13:25" as "13:25". Both run inside the caller's transaction.
 */
final class ProgramTimes
{
    public const ZONE_CHANGED = 'The time zone of the conference changed meanwhile. Please check the times again.';

    /** Locks the conference, so that its zone and the times of its program change one after the other. False when the zone is another one than the times were read in. */
    public static function lock(Conference $conference): bool
    {
        return Conference::query()->whereKey($conference->id)->lockForUpdate()->value('timezone') === $conference->timezone;
    }

    /**
     * Moves the talks and items of a session to the session's day, at the same local times.
     *
     * @return int how many moved
     *
     * @throws ProgramTimeMissing when one of the times does not exist on that day
     */
    public static function followDay(ConferenceSession $session, string $zone): int
    {
        $day = $session->startsIn($zone)->format('Y-m-d');
        $moved = 0;
        foreach ($session->slots()->lockForUpdate()->get() as $slot) {
            if ($slot->startsIn($zone)->format('Y-m-d') === $day) {
                continue;
            }
            $slot->forceFill([
                'starts_at' => self::utc($day.' '.$slot->startsIn($zone)->format('H:i:s'), $zone),
                'ends_at' => self::utc($day.' '.$slot->endsIn($zone)->format('H:i:s'), $zone),
            ])->save();
            $moved++;
        }

        return $moved;
    }

    /**
     * Keeps the local times of the whole program when the conference gets another time zone.
     *
     * @return int how many sessions the program has
     *
     * @throws ProgramTimeMissing when one of the times does not exist in the new zone
     */
    public static function followZone(Conference $conference, string $from, string $to): int
    {
        $sessions = ConferenceSession::query()->where('conference_id', $conference->id)->orderBy('id')->lockForUpdate()->get();
        foreach ($sessions as $session) {
            foreach ([$session, ...$session->slots()->lockForUpdate()->get()] as $row) {
                $row->forceFill(['starts_at' => self::same($row->starts_at, $from, $to), 'ends_at' => self::same($row->ends_at, $from, $to)])->save();
            }
        }

        return $sessions->count();
    }

    private static function same(CarbonInterface $time, string $from, string $to): CarbonImmutable
    {
        return self::utc(CarbonImmutable::instance($time)->setTimezone($from)->format('Y-m-d H:i:s'), $to);
    }

    /** A local time as UTC. */
    private static function utc(string $wanted, string $zone): CarbonImmutable
    {
        $local = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $wanted, $zone);
        // A time inside the hour that is skipped in spring comes back as another time (as in R4-11).
        if ($local->format('Y-m-d H:i:s') !== $wanted) {
            throw new ProgramTimeMissing(substr($wanted, 11, 5));
        }

        return $local->utc();
    }
}
