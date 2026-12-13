<?php

namespace Tests\Support;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Invented conference, program and agenda rows for the R4-14 tests. The conference EXCONFAG sits in New York (UTC-5 in
 * November 2027) from 9 to 11 November 2027, its program is published, and "today" is pinned by the test with travelTo.
 */
trait MakesAgenda
{
    use MakesProgram;

    protected Conference $conference;

    protected ConferenceRoom $hallA;

    protected ConferenceRoom $hallB;

    protected ConferenceSession $session;

    protected function makeAgendaConference(string $slug = 'exconfag', string $status = Conference::UPCOMING, string $start = '2027-11-09', string $end = '2027-11-11'): Conference
    {
        return Conference::factory()->create([
            'slug' => $slug, 'name' => strtoupper($slug), 'status' => $status, 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'start_date' => $start, 'end_date' => $end, 'program_published_at' => '2027-10-01 10:00:00',
        ]);
    }

    /** The default conference with two halls and one parallel session on 9 November, 09:00 to 12:00 New York time. */
    protected function setUpAgenda(): void
    {
        $this->travelTo('2027-11-01 12:00:00');
        $this->conference = $this->makeAgendaConference();
        $this->hallA = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $this->hallB = $this->makeRoom($this->conference, 'Hall B (example)', 2);
        $this->session = $this->makeSession($this->conference, 'Parallel session 1', '2027-11-09 14:00:00', '2027-11-09 17:00:00');
    }

    protected function makeAbstractFor(Conference $conference, string $title, string $status = ConferenceAbstract::PUBLISHED): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->make(['title' => $title]);
        $abstract->conference_id = $conference->id;
        $abstract->status = $status;
        $abstract->save();

        return $abstract;
    }

    /** A talk with a published abstract (times in UTC). */
    protected function talk(string $title, string $starts = '2027-11-09 14:10:00', string $ends = '2027-11-09 14:30:00', ?ConferenceRoom $room = null, ?ConferenceSession $session = null, string $status = ConferenceAbstract::PUBLISHED, ?Conference $conference = null): ConferenceSlot
    {
        $abstract = $this->makeAbstractFor($conference ?? $this->conference, $title, $status);

        return $this->makeSlot($session ?? $this->session, $room ?? $this->hallA, $abstract, $starts, $ends);
    }

    /** An item without an abstract (a keynote and the like) in no room. */
    protected function item(string $title, string $starts = '2027-11-09 14:00:00', string $ends = '2027-11-09 14:10:00', ?ConferenceSession $session = null): ConferenceSlot
    {
        return $this->makeSlot($session ?? $this->session, null, null, $starts, $ends, $title);
    }

    protected function inAgenda(User $member, ConferenceSlot ...$slots): void
    {
        foreach ($slots as $slot) {
            DB::table('conference_agenda_items')->insert(['user_id' => $member->id, 'conference_slot_id' => $slot->id, 'created_at' => now()]);
        }
    }

    protected function agendaCount(?User $member = null): int
    {
        $query = DB::table('conference_agenda_items');

        return $member === null ? $query->count() : $query->where('user_id', $member->id)->count();
    }

    protected function agendaUrl(ConferenceSlot $slot, ?Conference $conference = null): string
    {
        return '/conferences/'.($conference ?? $this->conference)->slug.'/agenda/'.$slot->id;
    }

    protected function programUrl(string $query = '', ?Conference $conference = null): string
    {
        return '/conferences/'.($conference ?? $this->conference)->slug.'/program'.$query;
    }

    protected function noRole(): User
    {
        $user = User::factory()->create();
        $user->roles()->delete();

        return $user;
    }
}
