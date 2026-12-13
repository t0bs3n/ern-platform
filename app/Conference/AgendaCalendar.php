<?php

namespace App\Conference;

use App\Calendar\CalendarEntry;
use App\Calendar\IcsWriter;
use App\Models\Conference;
use App\Models\ConferenceSlot;
use Illuminate\Support\Collection;

/**
 * The calendar file of a personal agenda (R4-16). Built on request from public slots only and never kept. One event per
 * slot: the title as the program shows it, the room and place, a link, and the times with the conference's zone. No author,
 * no speaker line and no name of the reader goes into the file (the file cannot be changed after it was downloaded).
 * The UID is the slot's own, so the same file for a member and a visitor, and an import again updates instead of doubling.
 */
final class AgendaCalendar
{
    /**
     * @param  Collection<int, ConferenceSlot>  $slots  Public slots, already in order.
     * @return Collection<int, CalendarEntry>
     */
    public static function entries(Conference $conference, Collection $slots): Collection
    {
        return $slots->map(function (ConferenceSlot $slot) use ($conference) {
            $place = collect([$slot->room?->name, $conference->place])->map(fn ($part) => trim((string) $part))->filter()->implode(', ');

            return new CalendarEntry(
                uid: 'conference-slot-'.$slot->id,
                title: $conference->name.': '.$slot->label(),
                kind: 'Conference',
                allDay: false,
                start: $slot->starts_at->toImmutable()->utc(),
                end: $slot->ends_at->toImmutable()->utc(),
                timezone: $conference->timezone,
                place: $place === '' ? null : $place,
                link: $slot->isTalk()
                    ? route('conferences.abstract', [$conference->slug, $slot->conference_abstract_id])
                    : route('conferences.show', [$conference, 'program']).'?day='.$slot->startsIn($conference->timezone)->toDateString().'#slot-'.$slot->id,
            );
        })->values();
    }

    /** @param  Collection<int, ConferenceSlot>  $slots */
    public static function file(Conference $conference, Collection $slots): string
    {
        return (new IcsWriter)->write(self::entries($conference, $slots), null, IcsWriter::host());
    }

    /**
     * The public slots of this conference among the given ids, by start. Anything else is simply missing.
     *
     * @param  list<int>  $ids
     * @return Collection<int, ConferenceSlot>
     */
    public static function publicSlotsAmong(Conference $conference, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return MemberAgenda::publicSlots($conference)
            ->whereIn('conference_slots.id', $ids)
            ->with(['conferenceAbstract:id,title', 'room:id,name'])
            ->orderBy('starts_at')->orderBy('conference_slots.id')
            ->get();
    }
}
