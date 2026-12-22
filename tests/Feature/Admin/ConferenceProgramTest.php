<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ContentLog;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesProgram;
use Tests\TestCase;

/** R4-11: the program editor. Rooms, sessions by day, times in the conference's time zone, the stream link, the log. */
class ConferenceProgramTest extends TestCase
{
    use MakesProgram;
    use RefreshDatabase;

    private Conference $conference;

    private User $team;

    private string $base = '/admin/conference/ernc27/program';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        // A conference in early November in New York: the clocks go back on Sunday 7 November 2027.
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc27', 'name' => 'ERNC27', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'start_date' => '2027-11-09', 'end_date' => '2027-11-11',
        ]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @return array<string, string> */
    private function sessionBody(array $override = []): array
    {
        return array_merge(['title' => 'Parallel session 1', 'kind' => 'parallel', 'day' => '2027-11-09', 'starts' => '13:25', 'ends' => '14:40', 'note' => '', 'stream_url' => ''], $override);
    }

    private function addSession(array $override = []): ConferenceSession
    {
        $this->actingAs($this->team)->post("{$this->base}/sessions", $this->sessionBody($override))->assertRedirect($this->base);

        return ConferenceSession::query()->latest('id')->firstOrFail();
    }

    public function test_the_page_lists_rooms_and_sessions_by_day_in_the_conference_zone(): void
    {
        $this->makeRoom($this->conference, 'Main Hall (example)', 1);
        $this->addSession();
        $this->addSession(['title' => 'Keynote 1', 'kind' => 'keynote', 'day' => '2027-11-10', 'starts' => '09:00', 'ends' => '10:00']);

        $this->actingAs($this->team)->get($this->base)->assertOk()
            ->assertSee('Program of ERNC27')
            ->assertSee('All times are Raleigh time')
            ->assertSee('Main Hall (example)')
            ->assertSeeInOrder(['Tuesday 9 November 2027', '13:25 to 14:40', 'Parallel session 1', 'Wednesday 10 November 2027', '09:00 to 10:00', 'Keynote 1']);
    }

    public function test_an_empty_program_says_so(): void
    {
        $this->actingAs($this->team)->get($this->base)->assertOk()->assertSee('No rooms yet.')->assertSee('No sessions yet.');
    }

    public function test_add_rename_and_remove_a_room(): void
    {
        $this->actingAs($this->team)->post("{$this->base}/rooms", ['name' => ' Main Hall (example) ', 'position' => '2'])->assertRedirect($this->base);
        $room = ConferenceRoom::firstOrFail();
        $this->assertSame('Main Hall (example)', $room->name);
        $this->assertSame(2, $room->position);

        $this->actingAs($this->team)->put("{$this->base}/rooms/{$room->id}", ['name' => 'Hall B (example)', 'position' => '1'])->assertRedirect($this->base);
        $this->assertSame('Hall B (example)', $room->fresh()->name);

        $this->actingAs($this->team)->delete("{$this->base}/rooms/{$room->id}")->assertRedirect($this->base);
        $this->assertSame(0, ConferenceRoom::count());

        $this->assertSame(
            [ContentLog::ROOM_ADDED, ContentLog::ROOM_EDITED, ContentLog::ROOM_REMOVED],
            ContentLog::where('kind', 'program')->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame([$room->id], ContentLog::where('kind', 'program')->pluck('item_id')->unique()->values()->all());
    }

    public function test_the_error_of_a_room_stands_at_the_field_of_the_form_that_was_sent(): void
    {
        $room = $this->makeRoom($this->conference, 'Hall A');
        $this->makeRoom($this->conference, 'Hall B');

        $html = $this->actingAs($this->team)->from($this->base)->followingRedirects()->put("{$this->base}/rooms/{$room->id}", ['name' => 'Hall B', 'position' => '1', 'room_form' => (string) $room->id])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'aria-invalid="true"'));
        $this->assertMatchesRegularExpression('/id="room-name-'.$room->id.'" name="name" type="text"\s+value="Hall B"\s+aria-describedby="room-name-'.$room->id.'-err"\s+aria-invalid="true"/', $html);
        $this->assertStringContainsString('id="room-name-'.$room->id.'-err">This conference already has a room with this name.', $html);

        $html = $this->actingAs($this->team)->from($this->base)->followingRedirects()->post("{$this->base}/rooms", ['name' => '', 'room_form' => 'new'])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'aria-invalid="true"'));
        $this->assertStringContainsString('id="room-name-new-err">Enter the name of the room.', $html);

        $html = $this->actingAs($this->team)->from($this->base)->followingRedirects()->post("{$this->base}/rooms", ['name' => ['x'], 'position' => '-1', 'room_form' => 'new'])->assertOk()->getContent();
        $this->assertStringContainsString('id="room-position-new-err">Enter a whole number', $html);

        // A form that says nothing, or nonsense, about itself: no field is marked, the notice at the top still says it.
        foreach ([[], ['room_form' => '999'], ['room_form' => ['new']]] as $form) {
            $html = $this->actingAs($this->team)->from($this->base)->followingRedirects()->post("{$this->base}/rooms", ['name' => ''] + $form)->assertOk()->getContent();
            $this->assertStringNotContainsString('aria-invalid="true"', $html);
            $this->assertSame(1, substr_count($html, 'Enter the name of the room.'));
        }
    }

    public function test_a_room_needs_a_name_that_is_new_in_this_conference(): void
    {
        $this->makeRoom($this->conference, 'Hall A');
        $post = fn (array $body) => $this->actingAs($this->team)->from($this->base)->post("{$this->base}/rooms", $body);

        $post(['name' => ''])->assertSessionHasErrors('name', null, 'room');
        $post(['name' => 'Hall A'])->assertSessionHasErrors('name', null, 'room');
        $post(['name' => str_repeat('a', 81)])->assertSessionHasErrors('name', null, 'room');
        $post(['name' => 'Hall C', 'position' => '-1'])->assertSessionHasErrors('position', null, 'room');
        $this->assertSame(1, ConferenceRoom::count());

        // The same name in another conference is fine, and a room can keep its own name when saved.
        $other = Conference::factory()->create();
        $this->makeRoom($other, 'Hall C');
        $post(['name' => 'Hall C'])->assertSessionHasNoErrors();
        $room = ConferenceRoom::where('conference_id', $this->conference->id)->where('name', 'Hall A')->firstOrFail();
        $this->actingAs($this->team)->put("{$this->base}/rooms/{$room->id}", ['name' => 'Hall A', 'position' => '5'])->assertSessionHasNoErrors();
    }

    public function test_a_room_with_talks_cannot_be_removed(): void
    {
        $room = $this->makeRoom($this->conference, 'Hall A');
        $session = $this->addSession();
        $this->makeSlot($session, $room);

        $this->actingAs($this->team)->from($this->base)->delete("{$this->base}/rooms/{$room->id}")
            ->assertRedirect($this->base)
            ->assertSessionHasErrors('room', null, 'room');
        $this->assertSame(1, ConferenceRoom::count());
        $this->assertSame(0, ContentLog::where('action', ContentLog::ROOM_REMOVED)->count());
        $html = $this->actingAs($this->team)->from($this->base)->followingRedirects()->delete("{$this->base}/rooms/{$room->id}")->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'has 1 talk and cannot be removed'));

        // The confirmation of the session says how many talks go with it.
        $this->actingAs($this->team)->get("{$this->base}/sessions/{$session->id}/delete")
            ->assertSee('Remove this session and its 1 talk from the program? The abstracts stay.');
    }

    public function test_add_edit_and_remove_a_session(): void
    {
        $session = $this->addSession(['note' => 'Rooms open at 13:00.']);
        $this->assertSame('Parallel session 1', $session->title);
        $this->assertSame('Rooms open at 13:00.', $session->note);

        $this->actingAs($this->team)->put("{$this->base}/sessions/{$session->id}", $this->sessionBody(['title' => 'Lunch', 'kind' => 'break', 'starts' => '12:00', 'ends' => '13:00']))
            ->assertRedirect($this->base);
        $session->refresh();
        $this->assertSame(['Lunch', 'break'], [$session->title, $session->kind]);
        $this->assertNull($session->note);

        $this->actingAs($this->team)->get("{$this->base}/sessions/{$session->id}")->assertOk()
            ->assertSee('value="12:00"', false)->assertSee('value="2027-11-09"', false);

        $this->actingAs($this->team)->get("{$this->base}/sessions/{$session->id}/delete")->assertOk()->assertSee('Remove Lunch from the program?');
        $this->actingAs($this->team)->delete("{$this->base}/sessions/{$session->id}")->assertRedirect($this->base);
        $this->assertSame(0, ConferenceSession::count());

        $this->assertSame(
            [ContentLog::CREATED, ContentLog::EDITED, ContentLog::DELETED],
            ContentLog::where('kind', 'program')->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame([$session->id], ContentLog::where('kind', 'program')->pluck('item_id')->unique()->values()->all());
    }

    public function test_times_are_stored_in_utc_and_read_back_in_the_conference_zone(): void
    {
        // 9 November 2027 is after the clocks went back (UTC-5); 6 November is before (UTC-4).
        $after = $this->addSession(['day' => '2027-11-09', 'starts' => '13:25', 'ends' => '14:40']);
        $before = $this->addSession(['day' => '2027-11-06', 'starts' => '13:25', 'ends' => '14:40']);

        $this->assertSame('2027-11-09 18:25:00', $after->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-11-09 19:40:00', $after->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-11-06 17:25:00', $before->starts_at->format('Y-m-d H:i:s'));

        foreach ([$after, $before] as $row) {
            $this->actingAs($this->team)->get("{$this->base}/sessions/{$row->id}")
                ->assertSee('value="13:25"', false)->assertSee('value="14:40"', false);
        }
        $this->assertSame('13:25', $after->fresh()->startsIn('America/New_York')->format('H:i'));
        $this->assertSame('13:25', $before->fresh()->startsIn('America/New_York')->format('H:i'));

        // The day of the change itself: 01:30 exists twice, 02:30 exists once, and a session that spans the change is longer.
        $span = $this->addSession(['day' => '2027-11-07', 'starts' => '00:30', 'ends' => '03:30']);
        $this->assertSame(4 * 60, (int) $span->starts_at->diffInMinutes($span->ends_at));
    }

    public function test_a_time_that_does_not_exist_is_refused(): void
    {
        // On 14 March 2027 the clocks in New York jump from 02:00 to 03:00.
        $this->actingAs($this->team)->from($this->base)->post("{$this->base}/sessions", $this->sessionBody(['day' => '2027-03-14', 'starts' => '02:30', 'ends' => '03:30']))
            ->assertSessionHasErrors(['starts' => 'This time does not exist on this day because the clocks change. Choose another time.']);
        $this->assertSame(0, ConferenceSession::count());
    }

    public function test_the_end_must_be_after_the_start(): void
    {
        $message = 'The end must be after the start, on the same day.';
        foreach (['13:25', '13:00'] as $end) {
            $this->actingAs($this->team)->from($this->base)->post("{$this->base}/sessions", $this->sessionBody(['ends' => $end]))->assertSessionHasErrors(['ends' => $message]);
        }
        $this->assertSame(0, ConferenceSession::count());
    }

    public function test_the_fields_are_checked(): void
    {
        $cases = [
            ['title' => ''], ['title' => str_repeat('a', 121)], ['kind' => 'lunch'], ['kind' => ''], ['day' => ''], ['day' => '2027-02-30'],
            ['day' => '9 November'], ['starts' => '25:00'], ['starts' => ''], ['ends' => '9.30'], ['note' => str_repeat('a', 301)],
        ];
        foreach ($cases as $override) {
            $this->actingAs($this->team)->from($this->base)->post("{$this->base}/sessions", $this->sessionBody($override))->assertSessionHasErrors();
        }
        $this->assertSame(0, ConferenceSession::count());
    }

    public function test_a_session_outside_the_conference_days_is_saved_with_a_warning(): void
    {
        $response = $this->actingAs($this->team)->post("{$this->base}/sessions", $this->sessionBody(['title' => 'Workshop day', 'kind' => 'workshop', 'day' => '2027-11-08']));
        $response->assertRedirect($this->base)->assertSessionHasNoErrors();
        $this->assertStringContainsString('outside the days of the conference', session('status'));
        $this->assertSame(1, ConferenceSession::count());
        $this->actingAs($this->team)->get($this->base)->assertSee('Outside the conference days');
    }

    public function test_a_session_inside_the_conference_days_has_no_warning(): void
    {
        $this->actingAs($this->team)->post("{$this->base}/sessions", $this->sessionBody());
        $this->assertStringNotContainsString('outside', session('status'));
    }

    public function test_the_day_is_judged_in_the_conference_zone(): void
    {
        // 23:30 on 11 November in New York is 04:30 on 12 November in UTC: still inside the conference.
        $this->actingAs($this->team)->post("{$this->base}/sessions", $this->sessionBody(['day' => '2027-11-11', 'starts' => '23:00', 'ends' => '23:30']));
        $this->assertStringNotContainsString('outside', session('status'));
    }

    public function test_every_kind_is_accepted(): void
    {
        foreach (array_keys(ConferenceSession::KINDS) as $kind) {
            $this->addSession(['kind' => $kind]);
        }
        $this->assertSame(['parallel', 'plenary', 'keynote', 'panel', 'poster', 'workshop', 'break'], array_keys(ConferenceSession::KINDS));
        $this->assertSame(7, ConferenceSession::count());
    }

    public function test_a_public_stream_link_is_stored_in_its_plain_form(): void
    {
        $session = $this->addSession(['stream_url' => 'https://youtu.be/abcdefghijk']);
        $this->assertSame('https://www.youtube.com/watch?v=abcdefghijk', $session->stream_url);
        $this->actingAs($this->team)->get($this->base)->assertSee('Watch online');

        $this->actingAs($this->team)->put("{$this->base}/sessions/{$session->id}", $this->sessionBody(['stream_url' => '']))->assertRedirect($this->base);
        $this->assertNull($session->fresh()->stream_url);
    }

    public function test_meeting_links_and_other_addresses_are_refused(): void
    {
        $meeting = 'Only public stream links. Meeting links go to registered people from the host.';
        foreach (['https://zoom.us/j/123456789?pwd=abc', 'https://teams.microsoft.com/l/meetup-join/abc', 'https://meet.google.com/abc-defg-hij'] as $address) {
            $this->actingAs($this->team)->from($this->base)->post("{$this->base}/sessions", $this->sessionBody(['stream_url' => $address]))
                ->assertSessionHasErrors(['stream_url' => $meeting]);
        }
        $this->actingAs($this->team)->from($this->base)->post("{$this->base}/sessions", $this->sessionBody(['stream_url' => 'http://www.youtube.com/watch?v=abcdefghijk']))
            ->assertSessionHasErrors(['stream_url' => 'Enter a link to a YouTube or Twitch stream, or to the ERN Live page.']);
        $this->assertSame(0, ConferenceSession::count());
    }

    public function test_the_log_holds_ids_and_words_only_and_reads_plainly(): void
    {
        $this->actingAs($this->team)->post("{$this->base}/rooms", ['name' => 'Secret Hall Name (example)']);
        $session = $this->addSession(['title' => 'Secret Session Title', 'note' => 'Secret note']);

        $this->assertSame(2, ContentLog::where('kind', 'program')->count());
        $this->assertStringNotContainsString('Secret', json_encode(ContentLog::all()->toArray()));
        $this->assertSame('Added program session '.$session->id, LogLines::describe('content', ContentLog::where('action', 'created')->firstOrFail()));
        $this->assertStringStartsWith('Added program room ', LogLines::describe('content', ContentLog::where('action', 'room_added')->firstOrFail()));
    }

    public function test_the_nav_and_the_conference_list_link_to_the_program(): void
    {
        $this->actingAs($this->team)->get('/admin/conference')->assertSee($this->base, false);
        $this->actingAs($this->team)->get('/admin/conference/ernc27')->assertSee($this->base, false);
    }

    public function test_the_session_form_is_escaped(): void
    {
        $this->addSession(['title' => '<script>x</script>', 'note' => '"><b>n</b>']);
        $this->actingAs($this->team)->get($this->base)->assertDontSee('<script>x</script>', false)->assertDontSee('<b>n</b>', false);
    }

    public function test_an_end_time_that_does_not_exist_is_refused_on_the_end_field(): void
    {
        $this->actingAs($this->team)->from($this->base)->post("{$this->base}/sessions", $this->sessionBody(['day' => '2027-03-14', 'starts' => '01:00', 'ends' => '02:30']))
            ->assertSessionHasErrors(['ends' => 'This time does not exist on this day because the clocks change. Choose another time.'])
            ->assertSessionDoesntHaveErrors('starts');
        $this->assertSame(0, ConferenceSession::count());
    }

    public function test_a_repeated_hour_is_stored_as_its_first_occurrence(): void
    {
        // 01:30 happens twice on 7 November 2027 in New York; the first one is still summer time (UTC-4).
        $session = $this->addSession(['day' => '2027-11-07', 'starts' => '01:30', 'ends' => '03:00']);
        $this->assertSame('2027-11-07 05:30:00', $session->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_a_room_name_is_escaped_everywhere_it_is_shown(): void
    {
        $name = '<b>x</b>';
        $room = $this->makeRoom($this->conference, $name);
        $session = $this->addSession();

        $this->actingAs($this->team)->get($this->base)->assertOk()->assertDontSee($name, false)->assertSee('&lt;b&gt;x&lt;/b&gt;', false);
        // Rooms have no page of their own: the rename form is on the list, and the messages after a save repeat the name.
        $this->actingAs($this->team)->from($this->base)->followingRedirects()->put("{$this->base}/rooms/{$room->id}", ['name' => '<i>y</i>', 'position' => '0'])
            ->assertDontSee('<i>y</i>', false)->assertSee('Saved the room: &lt;i&gt;y&lt;/i&gt;.', false);
        $this->actingAs($this->team)->from($this->base)->followingRedirects()->delete("{$this->base}/rooms/{$room->id}")
            ->assertDontSee('<i>y</i>', false)->assertSee('Removed the room: &lt;i&gt;y&lt;/i&gt;.', false);
        // The session pages show no room name; they must still render.
        $this->actingAs($this->team)->get("{$this->base}/sessions/{$session->id}")->assertOk();
    }

    public function test_talks_move_with_their_session_to_another_day_and_keep_their_times(): void
    {
        // 6 November is before the clocks go back, 9 November after: the same local time is another time in UTC.
        $session = $this->addSession();
        $other = $this->addSession(['title' => 'Stays', 'starts' => '15:00', 'ends' => '16:00']);
        $slot = $this->makeSlot($session, null, null, '2027-11-09 18:25:00', '2027-11-09 18:45:00');
        $stays = $this->makeSlot($other, null, null, '2027-11-09 20:00:00', '2027-11-09 20:20:00');

        $this->actingAs($this->team)->put("{$this->base}/sessions/{$session->id}", $this->sessionBody(['day' => '2027-11-06']))
            ->assertRedirect($this->base)->assertSessionHas('status', fn (string $text) => str_contains($text, 'Its talk moved to the new day.'));

        $this->assertSame(['2027-11-06 13:25', '2027-11-06 13:45'], [$slot->fresh()->startsIn('America/New_York')->format('Y-m-d H:i'), $slot->fresh()->endsIn('America/New_York')->format('Y-m-d H:i')]);
        $this->assertSame('2027-11-06 17:25', $slot->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2027-11-09 20:00', $stays->fresh()->starts_at->format('Y-m-d H:i'));

        $this->actingAs($this->team)->put("{$this->base}/sessions/{$session->id}", $this->sessionBody(['day' => '2027-11-06', 'title' => 'New title']))
            ->assertSessionHas('status', fn (string $text) => ! str_contains($text, 'moved'));
    }

    public function test_a_move_to_a_day_without_that_hour_is_refused_and_changes_nothing(): void
    {
        $session = $this->addSession(['starts' => '02:00', 'ends' => '04:00']);
        $slot = $this->makeSlot($session, null, null, '2027-11-09 07:30:00', '2027-11-09 08:30:00');

        // On 14 March 2027 New York skips 02:00 to 02:59. The session itself starts at 01:00, the talk at 02:30.
        $this->actingAs($this->team)->put("{$this->base}/sessions/{$session->id}", $this->sessionBody(['day' => '2027-03-14', 'starts' => '01:00', 'ends' => '04:00']))
            ->assertSessionHasErrors('day');

        $this->assertSame('2027-11-09 07:30:00', $slot->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-11-09 07:00:00', $session->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_a_corrected_time_zone_keeps_the_typed_times_of_the_program(): void
    {
        $session = $this->addSession();
        $slot = $this->makeSlot($session, null, null, '2027-11-09 18:25:00', '2027-11-09 18:45:00');
        $foreign = $this->makeSession(Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'timezone' => 'America/New_York']));
        $body = ['theme' => 'T', 'place' => 'P', 'mode' => 'In person', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'upcoming'];

        $this->actingAs($this->team)->put('/admin/conference/ernc27', $body + ['timezone' => 'Europe/Berlin', 'time_label' => 'Berlin time'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $text) => str_contains($text, 'stay as they were typed'));

        $this->assertSame('13:25', $session->fresh()->startsIn('Europe/Berlin')->format('H:i'));
        $this->assertSame('14:40', $session->fresh()->endsIn('Europe/Berlin')->format('H:i'));
        $this->assertSame('2027-11-09 12:25', $slot->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2027-11-09 14:00', $foreign->fresh()->starts_at->format('Y-m-d H:i'));

        $this->actingAs($this->team)->put('/admin/conference/ernc27', $body + ['timezone' => 'Europe/Berlin', 'time_label' => 'Berlin time'])
            ->assertSessionHas('status', 'Saved: ERNC27');
        $this->assertSame('2027-11-09 12:25', $slot->fresh()->starts_at->format('Y-m-d H:i'));
    }

    public function test_a_new_time_zone_without_one_of_the_times_is_refused_and_saves_nothing(): void
    {
        // Berlin skips 02:00 to 02:59 on 28 March 2027, New York does not.
        $session = $this->makeSession($this->conference, 'Early', '2027-03-28 06:30:00', '2027-03-28 08:00:00');
        $body = ['theme' => 'T', 'place' => 'P', 'mode' => 'In person', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'upcoming'];

        $this->actingAs($this->team)->put('/admin/conference/ernc27', $body + ['timezone' => 'Europe/Berlin', 'time_label' => 'Berlin time'])->assertSessionHasErrors('timezone');

        $this->assertSame('America/New_York', $this->conference->fresh()->timezone);
        $this->assertSame('2027-03-28 06:30', $session->fresh()->starts_at->format('Y-m-d H:i'));
    }

    public function test_a_save_with_times_read_in_a_zone_that_changed_meanwhile_is_refused(): void
    {
        $session = $this->addSession();
        $body = ['theme' => 'T', 'place' => 'P', 'mode' => 'In person', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'upcoming'];
        // Somebody else changes the zone right after this request has read the conference.
        $change = true;
        Conference::retrieved(function () use (&$change) {
            if ($change) {
                $change = false;
                DB::table('conferences')->where('slug', 'ernc27')->update(['timezone' => 'Europe/Berlin']);
            }
        });

        $this->actingAs($this->team)->put("{$this->base}/sessions/{$session->id}", $this->sessionBody(['starts' => '10:00', 'ends' => '11:00']))->assertSessionHasErrors('starts');

        DB::table('conferences')->where('slug', 'ernc27')->update(['timezone' => 'America/New_York']);
        $change = true;
        $this->actingAs($this->team)->put('/admin/conference/ernc27', $body + ['timezone' => 'America/New_York', 'time_label' => 'Raleigh time'])->assertSessionHasErrors('timezone');
        $this->assertSame('2027-11-09 18:25', $session->fresh()->starts_at->format('Y-m-d H:i'));
    }

    public function test_a_talk_saved_while_its_session_moves_is_refused(): void
    {
        $session = $this->addSession();
        $change = true;
        ConferenceSession::retrieved(function (ConferenceSession $read) use (&$change) {
            if ($change) {
                $change = false;
                DB::table('conference_sessions')->where('id', $read->id)->update(['starts_at' => '2027-11-10 18:25:00', 'ends_at' => '2027-11-10 19:40:00']);
            }
        });

        $this->actingAs($this->team)->post("{$this->base}/sessions/{$session->id}/items", ['title' => 'Welcome', 'starts' => '13:30', 'ends' => '13:40'])
            ->assertSessionHasErrors('starts', null, 'item');
        $this->assertSame(0, $session->slots()->count());
    }

    /** R4-40 */
    public function test_an_old_page_of_a_session_is_refused_and_changes_nothing(): void
    {
        $session = $this->addSession();
        $url = "{$this->base}/sessions/{$session->id}";
        $page = $this->actingAs($this->team)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->actingAs($this->team)->put($url, $this->sessionBody(['title' => 'Corrected', 'seen' => $m[1]]))->assertSessionHasNoErrors();

        $this->actingAs($this->team)->from($url)->followingRedirects()->put($url, $this->sessionBody(['title' => 'The old title', 'seen' => $m[1]]))
            ->assertOk()->assertSee(SeenStamp::STALE)->assertSee('name="seen" value="'.$m[1].'"', false);
        $this->assertSame('Corrected', $session->fresh()->title);
    }

    /** R4-40 */
    public function test_an_old_page_does_not_rename_a_room_back(): void
    {
        $room = $this->makeRoom($this->conference, 'Main Hall (example)', 1);
        $url = "{$this->base}/rooms/{$room->id}";
        $page = $this->actingAs($this->team)->get($this->base)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->put($url, ['name' => 'Hall B (example)', 'position' => '1', 'room_form' => $room->id, 'seen' => $m[1]])->assertSessionHasNoErrors();

        $old = ['name' => 'Main Hall (example)', 'position' => '2', 'room_form' => (string) $room->id, 'seen' => $m[1]];
        $this->from($this->base)->followingRedirects()->put($url, $old)->assertOk()->assertSee(SeenStamp::STALE)->assertSee('name="seen" value="'.$m[1].'"', false);
        $this->assertSame('Hall B (example)', $room->fresh()->name);
    }
}
