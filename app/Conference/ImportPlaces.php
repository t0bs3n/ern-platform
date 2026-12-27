<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The places in the program that the abstract file names (R4-17): the column "Session details", one cell per talk, like
 * "Session 3: Esports and Health; 2027-09-16; 13:30-13:50; Room A" (form agreed with Tobi on 22 December 2026).
 *
 * Sessions are found by name and day, rooms by name (capitals do not count), or made. The times are the conference's own.
 * Reasons are fixed words: nothing from a cell is ever in one.
 *
 * @phpstan-type Place array{session: string, day: string, room: string, starts: CarbonImmutable, ends: CarbonImmutable}
 */
final class ImportPlaces
{
    public const FORM = 'session details not in the form "Session; 2027-09-16; 13:30-13:50; Room"';

    public const OUTSIDE = 'time outside this session in the program';

    public const SEVERAL = 'more than one session of this name fits';

    /** A day further from the conference than this is a typing mistake, for example in the year. */
    private const DAYS_AROUND = 7;

    /** @return Place|string the place with its times in UTC, or the reason word */
    public static function parse(string $cell, Conference $conference): array|string
    {
        // From the right: a semicolon in the name of the session does no harm.
        if (preg_match('/^(.*\S)\s*;\s*([0-9]{4}-[0-9]{2}-[0-9]{2})\s*;\s*((?:[01]?[0-9]|2[0-3]):[0-5][0-9])\s*[-\x{2013}]\s*((?:[01]?[0-9]|2[0-3]):[0-5][0-9])\s*;\s*([^;]*[^;\s])$/u', $cell, $m) !== 1) {
            return self::FORM;
        }
        [, $session, $day, $from, $to, $room] = $m;
        if (mb_strlen($session) > 120) {
            return 'session name too long';
        }
        if (mb_strlen($room) > 80) {
            return 'room name too long';
        }
        [$year, $month, $date] = array_map(intval(...), explode('-', $day));
        if (! checkdate($month, $date, $year)) {
            return 'session day does not exist';
        }
        if ($day < $conference->start_date->copy()->subDays(self::DAYS_AROUND)->toDateString()
            || $day > $conference->end_date->copy()->addDays(self::DAYS_AROUND)->toDateString()) {
            return 'session day not near the conference';
        }
        $starts = self::utc($day, $from, $conference->timezone);
        $ends = self::utc($day, $to, $conference->timezone);
        if ($starts === null || $ends === null) {
            return 'session time does not exist on this day';
        }
        if ($ends->lessThanOrEqualTo($starts)) {
            return 'session end not after its start';
        }

        return ['session' => $session, 'day' => $day, 'room' => $room, 'starts' => $starts, 'ends' => $ends];
    }

    /**
     * Checks the places against the program as it is.
     *
     * @param  array<int, Place>  $places  by row number
     * @return array{refused: array<int, string>, rooms: int, sessions: int, found: array<int, array{?int, ?int}>} the rows that do not fit with their reason, how many rooms and sessions are new, and the ids of the session and the room of each row (null for a new one)
     */
    public static function check(Conference $conference, array $places): array
    {
        $sessions = self::sessions($conference);
        $rooms = self::rooms($conference);
        $refused = [];
        $ids = [];
        $newRooms = [];
        $newSessions = [];
        foreach ($places as $number => $place) {
            $found = self::find($sessions, $place);
            if (is_string($found)) {
                $refused[$number] = $found;

                continue;
            }
            if ($found === null) {
                $newSessions[self::key($place)] = true;
            }
            if (! $rooms->has(self::name($place['room']))) {
                $newRooms[self::name($place['room'])] = true;
            }
            $ids[$number] = [$found?->id, $rooms->get(self::name($place['room']))?->id];
        }

        return ['refused' => $refused, 'rooms' => count($newRooms), 'sessions' => count($newSessions), 'found' => $ids];
    }

    /**
     * Places the talks. Inside the caller's transaction, with the conference locked: the program is read again here. The mark
     * that makes the program public is never touched.
     *
     * @param  array<int, array{place: Place, abstract: ConferenceAbstract}>  $talks  by row number
     * @param  int  $current  set to the row being placed, for the message of a database error
     * @return array{talks: int, rooms: int, sessions: int}
     *
     * @throws ImportPlaceRefused when a session was changed since the file was checked
     */
    public static function save(Conference $conference, array $talks, int &$current): array
    {
        $sessions = self::sessions($conference, true);
        $rooms = self::rooms($conference, true);
        $made = ['talks' => 0, 'rooms' => 0, 'sessions' => 0];

        $groups = [];
        foreach ($talks as $number => $talk) {
            $groups[self::key($talk['place'])][$number] = $talk;
        }
        foreach ($groups as $group) {
            $new = null;
            foreach ($group as $number => $talk) {
                $current = $number;
                $place = $talk['place'];
                $session = self::find($sessions, $place);
                if (is_string($session)) {
                    throw new ImportPlaceRefused($number, $session);
                }
                $session ??= $new ??= self::makeSession($conference, $group, $made);

                $room = $rooms->get(self::name($place['room']));
                if ($room === null) {
                    $room = new ConferenceRoom(['name' => $place['room'], 'position' => min(65535, (int) $rooms->max('position') + 1)]);
                    $room->conference_id = $conference->id;
                    $room->save();
                    $rooms->put(self::name($place['room']), $room);
                    $made['rooms']++;
                }

                (new ConferenceSlot)->forceFill([
                    'conference_session_id' => $session->id,
                    'conference_room_id' => $room->id,
                    'conference_abstract_id' => $talk['abstract']->id,
                    'starts_at' => $place['starts'],
                    'ends_at' => $place['ends'],
                ])->save();
                $made['talks']++;
            }
        }

        return $made;
    }

    /**
     * A new session from the first start to the last end of its talks in the file.
     *
     * @param  non-empty-array<int, array{place: Place, abstract: ConferenceAbstract}>  $group
     * @param  array{talks: int, rooms: int, sessions: int}  $made
     */
    private static function makeSession(Conference $conference, array $group, array &$made): ConferenceSession
    {
        $places = array_column($group, 'place');
        $formats = array_values(array_unique(array_map(fn (array $talk) => (string) $talk['abstract']->format, $group)));
        $session = new ConferenceSession([
            'title' => $places[0]['session'],
            'kind' => count($formats) === 1 && in_array($formats[0], ['poster', 'panel', 'workshop'], true) ? $formats[0] : 'parallel',
        ]);
        $session->forceFill([
            'conference_id' => $conference->id,
            'starts_at' => min(array_column($places, 'starts')),
            'ends_at' => max(array_column($places, 'ends')),
        ])->save();
        $made['sessions']++;

        return $session;
    }

    /**
     * The session of this name and day that holds the times of the talk.
     *
     * @param  Collection<string, Collection<int, ConferenceSession>>  $sessions
     * @param  Place  $place
     * @return ConferenceSession|string|null null when there is no session of this name and day, or the reason word
     */
    private static function find(Collection $sessions, array $place): ConferenceSession|string|null
    {
        $same = $sessions->get(self::key($place));
        if ($same === null) {
            return null;
        }
        $fits = $same->filter(fn (ConferenceSession $session) => $session->starts_at <= $place['starts'] && $session->ends_at >= $place['ends']);

        return match ($fits->count()) {
            0 => self::OUTSIDE,
            1 => $fits->first(),
            default => self::SEVERAL,
        };
    }

    /** @return Collection<string, Collection<int, ConferenceSession>> */
    private static function sessions(Conference $conference, bool $lock = false): Collection
    {
        return collect($conference->sessions()->when($lock, fn ($query) => $query->lockForUpdate())->get()->all())
            ->groupBy(fn (ConferenceSession $session) => self::key(['session' => $session->title, 'day' => $session->startsIn($conference->timezone)->toDateString()]));
    }

    /** @return Collection<string, ConferenceRoom> */
    private static function rooms(Conference $conference, bool $lock = false): Collection
    {
        return collect($conference->rooms()->when($lock, fn ($query) => $query->lockForUpdate())->get()->all())
            ->keyBy(fn (ConferenceRoom $room) => self::name($room->name));
    }

    /** @param  array{session: string, day: string, ...}  $place */
    private static function key(array $place): string
    {
        return $place['day'].' '.self::name($place['session']);
    }

    /** A name without what the database ignores as well: capitals, accents, wide letters, and "ss", "oe", "ae" for the joined letters. */
    private static function name(string $name): string
    {
        $plain = \Normalizer::normalize(trim($name), \Normalizer::FORM_KD);
        $folded = mb_convert_case(preg_replace('/\p{Mn}+/u', '', $plain === false ? $name : $plain) ?? $name, MB_CASE_FOLD);

        return strtr($folded, ['œ' => 'oe', 'æ' => 'ae']);
    }

    /** A time of the conference's own zone as UTC; null when it does not exist on that day (the clocks jump forward), as in the program editor. */
    private static function utc(string $day, string $time, string $zone): ?CarbonImmutable
    {
        $wanted = $day.' '.str_pad($time, 5, '0', STR_PAD_LEFT);
        $local = CarbonImmutable::createFromFormat('!Y-m-d H:i', $wanted, $zone);

        return $local === null || $local === false || $local->format('Y-m-d H:i') !== $wanted ? null : $local->utc();
    }
}
