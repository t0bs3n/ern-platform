<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSlot;
use Illuminate\Support\Collection;

/**
 * Warnings for the program editor (R4-12). They warn, never refuse: two talks in one room that overlap, a talk outside
 * the times of its session, a talk whose abstract is not published. An item without a room is in every room, so it
 * overlaps with every slot at the same time. Touching times (one ends when the next begins) do not overlap.
 */
final class ProgramWarnings
{
    public const UNPUBLISHED = 'Visitors do not see this talk until its abstract is published.';

    /**
     * The warnings of every slot of the conference, by slot id (only slots that have one).
     *
     * @return array<int, list<string>>
     */
    public static function forConference(Conference $conference): array
    {
        $zone = $conference->timezone;
        $sessions = $conference->sessions()->with(['slots.conferenceAbstract', 'slots.room'])->get();
        /** @var Collection<int, ConferenceSlot> $all */
        $all = $sessions->flatMap(fn ($session) => $session->slots)->values();
        $warnings = [];

        foreach ($sessions as $session) {
            foreach ($session->slots as $slot) {
                if ($slot->starts_at->lt($session->starts_at) || $slot->ends_at->gt($session->ends_at)) {
                    $warnings[$slot->id][] = 'This is outside the times of its session ('.$session->startsIn($zone)->format('H:i').' to '.$session->endsIn($zone)->format('H:i').').';
                }
                if ($slot->isTalk() && $slot->conferenceAbstract?->status !== ConferenceAbstract::PUBLISHED) {
                    $warnings[$slot->id][] = self::UNPUBLISHED;
                }
            }
        }

        // Plain numbers, read once per slot: reading a time from the model makes a new Carbon object each time.
        $from = $all->map(fn ($slot) => $slot->starts_at->getTimestamp())->all();
        $to = $all->map(fn ($slot) => $slot->ends_at->getTimestamp())->all();
        foreach ($all as $i => $slot) {
            foreach ($all as $j => $other) {
                if ($i === $j || $from[$i] >= $to[$j] || $from[$j] >= $to[$i]) {
                    continue;
                }
                if (self::sameRoom($slot, $other)) {
                    $warnings[$slot->id][] = 'This overlaps with "'.$other->label().'" ('.$other->startsIn($zone)->format('H:i').' to '.$other->endsIn($zone)->format('H:i').($other->room ? ', '.$other->room->name : '').').';
                }
            }
        }

        return $warnings;
    }

    private static function sameRoom(ConferenceSlot $a, ConferenceSlot $b): bool
    {
        return $a->conference_room_id === null || $b->conference_room_id === null || $a->conference_room_id === $b->conference_room_id;
    }
}
