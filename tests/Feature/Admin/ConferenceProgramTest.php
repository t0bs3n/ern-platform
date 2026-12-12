<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        // The table of talks comes with R4-12. A table stands in for it here. DDL on MySQL or MariaDB would end
        // the test transaction, so this runs on SQLite only (there the table is rolled back with the transaction).
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Stands in for the table of R4-12 on SQLite only.');
        }
        Schema::create('conference_slots', function ($table) {
            $table->id();
            $table->unsignedBigInteger('conference_session_id');
            $table->unsignedBigInteger('conference_room_id')->nullable();
        });
        $room = $this->makeRoom($this->conference, 'Hall A');
        $session = $this->addSession();
        DB::table('conference_slots')->insert(['conference_session_id' => $session->id, 'conference_room_id' => $room->id]);

        $this->actingAs($this->team)->from($this->base)->delete("{$this->base}/rooms/{$room->id}")
            ->assertRedirect($this->base)
            ->assertSessionHasErrors('room', null, 'room');
        $this->assertSame(1, ConferenceRoom::count());
        $this->assertSame(0, ContentLog::where('action', ContentLog::ROOM_REMOVED)->count());
        $this->actingAs($this->team)->from($this->base)->followingRedirects()->delete("{$this->base}/rooms/{$room->id}")
            ->assertSee('has 1 talk and cannot be removed');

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
}
