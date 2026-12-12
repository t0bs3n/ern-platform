<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * What visitors see of a conference program (R4-13, docs/DATA_MODEL.md "Release 4").
 *
 * A slot is public when the program is published and, for a talk, its abstract is published. A slot that is not public
 * is left out everywhere, never marked. The caller has already refused a draft conference. Times are stored in UTC and
 * shown in the conference's zone; every time is also printed in a `<time datetime="...Z">` element, so R4-33 can show the
 * visitor's own time in the browser.
 */
final class ProgramPage
{
    /** The columns of an abstract the program needs. Never the transcript. */
    private const ABSTRACT_COLUMNS = 'id,conference_id,title,byline,format,status';

    /**
     * The sessions with their public slots, oldest first. A session whose talks are all not public is left out;
     * a session without any slot stays (a break or a keynote is just its title).
     *
     * @return Collection<int, ConferenceSession>
     */
    public static function sessions(Conference $conference): Collection
    {
        if (! $conference->programIsPublished()) {
            return collect();
        }

        $kept = collect();
        foreach ($conference->sessions()->with(['slots.conferenceAbstract:'.self::ABSTRACT_COLUMNS, 'slots.room'])->get() as $session) {
            $had = $session->slots->isNotEmpty();
            $session->setRelation('slots', $session->slots->filter(fn (ConferenceSlot $slot) => self::isPublic($slot))->values());
            if ($session->slots->isNotEmpty() || ! $had) {
                $kept->push($session);
            }
        }

        return $kept;
    }

    private static function isPublic(ConferenceSlot $slot): bool
    {
        return ! $slot->isTalk() || $slot->conferenceAbstract?->status === ConferenceAbstract::PUBLISHED;
    }

    /** True when the Program tab of a past conference has something to show. */
    public static function hasContent(Conference $conference): bool
    {
        return $conference->programIsPublished() && self::sessions($conference)->contains(fn (ConferenceSession $s) => $s->slots->isNotEmpty());
    }

    /**
     * The days that have sessions, as date (in the conference's zone) to its number of talks and items, in order.
     *
     * @param  Collection<int, ConferenceSession>  $sessions
     * @return array<string, int>
     */
    public static function days(Conference $conference, Collection $sessions): array
    {
        $days = [];
        foreach ($sessions as $session) {
            $day = $session->startsIn($conference->timezone)->toDateString();
            $days[$day] = ($days[$day] ?? 0) + $session->slots->count();
        }
        ksort($days);

        return $days;
    }

    /** The day asked for when it has sessions, otherwise the first day with sessions ("" when there are none). */
    public static function chooseDay(array $days, mixed $asked): string
    {
        if (is_string($asked) && array_key_exists($asked, $days)) {
            return $asked;
        }

        return (string) (array_key_first($days) ?? '');
    }

    /**
     * The sessions of one day, each with its slots by room: `entries` (an item in every room), then `rooms`.
     *
     * @param  Collection<int, ConferenceSession>  $sessions
     * @return list<array{session: ConferenceSession, plenary: Collection<int, ConferenceSlot>, rooms: list<array{name: string, slots: Collection<int, ConferenceSlot>}>}>
     */
    public static function cardsFor(Conference $conference, Collection $sessions, string $day): array
    {
        $cards = [];
        $order = $conference->rooms()->pluck('id')->flip();
        foreach ($sessions as $session) {
            if ($session->startsIn($conference->timezone)->toDateString() !== $day) {
                continue;
            }
            $plenary = $session->slots->filter(fn (ConferenceSlot $slot) => $slot->conference_room_id === null)->values();
            $rooms = $session->slots->filter(fn (ConferenceSlot $slot) => $slot->conference_room_id !== null)
                ->groupBy('conference_room_id')
                ->sortBy(fn (Collection $slots, $roomId) => $order[$roomId] ?? PHP_INT_MAX)
                ->map(fn (Collection $slots) => ['name' => (string) $slots->first()->room?->name, 'slots' => $slots->values()])
                ->values()
                ->all();
            $cards[] = ['session' => $session, 'plenary' => $plenary, 'rooms' => $rooms];
        }

        return $cards;
    }

    /** A time in the conference's zone as an element: "13:25" with the exact UTC moment for the browser. */
    public static function time(Carbon $moment, Conference $conference): HtmlString
    {
        $utc = $moment->copy()->utc()->format('Y-m-d\TH:i:s\Z');

        return new HtmlString('<time datetime="'.e($utc).'">'.e($moment->copy()->setTimezone($conference->timezone)->format('H:i')).'</time>');
    }

    /**
     * Where each of the given abstracts sits in the program, by abstract id: the day, the start, and the session line
     * "Session <title> · <Weekday, d Month yyyy> · <time> · <room>". Empty before the program is published; an abstract
     * that is not in the program is not in the result (one query).
     *
     * @param  Collection<int, ConferenceAbstract>  $abstracts
     * @return array<int, array{day: string, starts: int, line: HtmlString, short: HtmlString}>
     */
    public static function placements(Conference $conference, Collection $abstracts): array
    {
        if (! $conference->programIsPublished() || $abstracts->isEmpty()) {
            return [];
        }
        $slots = ConferenceSlot::query()
            ->whereIn('conference_abstract_id', $abstracts->pluck('id')->all())
            ->whereHas('session', fn ($q) => $q->where('conference_id', $conference->id))
            ->with(['session', 'room'])
            ->get();

        $zone = $conference->timezone;
        $placements = [];
        foreach ($slots as $slot) {
            $start = $slot->startsIn($zone);
            $title = (string) $slot->session->title;
            // "Parallel session 1" already says it: the word is added only when the title lacks it.
            $name = preg_match('/\bsession\b/i', $title) === 1 ? $title : 'Session '.$title;
            $when = self::time($slot->starts_at, $conference)->toHtml().' ('.e($conference->time_label).')';
            $room = $slot->room !== null ? [e($slot->room->name)] : [];
            $parts = array_merge([e($name), e($start->format('l, j F Y')), $when], $room);
            // The list is short, as in the mockup: "Session 1 · Mon 9 Nov · 13:25 (Raleigh time) · Hall A".
            $short = array_merge([e($name), e($start->format('D j M')), $when], $room);
            $placements[(int) $slot->conference_abstract_id] = [
                'day' => $start->toDateString(),
                'starts' => $slot->starts_at->getTimestamp(),
                'line' => new HtmlString(implode(' · ', $parts)),
                'short' => new HtmlString(implode(' · ', $short)),
            ];
        }

        return $placements;
    }

    /** The public stream address of a session: the stored one, parsed again, or null. */
    public static function streamUrl(ConferenceSession $session): ?string
    {
        return filled($session->stream_url) ? StreamLink::parse((string) $session->stream_url) : null;
    }

    /** The newest past conference whose program has something to show (the card "How the program will look"). */
    public static function newestPastWithProgram(): ?Conference
    {
        foreach (Conference::past()->whereNotNull('program_published_at')->get() as $past) {
            if (self::hasContent($past)) {
                return $past;
            }
        }

        return null;
    }
}
