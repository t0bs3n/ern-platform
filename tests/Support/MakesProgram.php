<?php

namespace Tests\Support;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;

/** Invented rooms and sessions for the program tests (R4-11). The conference id is not mass assignable, so it is forced. */
trait MakesProgram
{
    protected function makeRoom(Conference $conference, string $name = 'Hall A (example)', int $position = 0): ConferenceRoom
    {
        $room = new ConferenceRoom(['name' => $name, 'position' => $position]);
        $room->forceFill(['conference_id' => $conference->id])->save();

        return $room;
    }

    protected function makeSession(Conference $conference, string $title = 'Access Session', string $starts = '2027-11-09 14:00:00', string $ends = '2027-11-09 15:00:00'): ConferenceSession
    {
        $session = new ConferenceSession(['title' => $title, 'kind' => 'parallel']);
        $session->forceFill(['conference_id' => $conference->id, 'starts_at' => $starts, 'ends_at' => $ends])->save();

        return $session;
    }

    /** A talk (with an abstract) or, without one, an item with a title; times in UTC. */
    protected function makeSlot(ConferenceSession $session, ?ConferenceRoom $room, ?ConferenceAbstract $abstract = null, string $starts = '2027-11-09 14:10:00', string $ends = '2027-11-09 14:30:00', ?string $title = 'An item'): ConferenceSlot
    {
        $slot = new ConferenceSlot($abstract === null ? ['title' => $title] : []);
        $slot->forceFill([
            'conference_session_id' => $session->id, 'conference_room_id' => $room?->id, 'conference_abstract_id' => $abstract?->id,
            'starts_at' => $starts, 'ends_at' => $ends,
        ])->save();

        return $slot;
    }
}
