<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\ProgramWarnings;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ContentLog;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesProgram;
use Tests\TestCase;

/** R4-12: talks and items in the sessions of the program, the warnings, and publishing the program. */
class ConferenceProgramSlotTest extends TestCase
{
    use MakesProgram;
    use RefreshDatabase;

    private Conference $conference;

    private User $team;

    private ConferenceSession $session;

    private ConferenceRoom $hallA;

    private ConferenceRoom $hallB;

    private string $base = '/admin/conference/ernc27/program';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc27', 'name' => 'ERNC27', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'start_date' => '2027-11-09', 'end_date' => '2027-11-11',
        ]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        // 13:25 to 14:40 in New York on 9 November 2027 (UTC-5).
        $this->session = $this->makeSession($this->conference, 'Parallel session 1', '2027-11-09 18:25:00', '2027-11-09 19:40:00');
        $this->hallA = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $this->hallB = $this->makeRoom($this->conference, 'Hall B (example)', 2);
    }

    private function url(string $tail = ''): string
    {
        return "{$this->base}/sessions/{$this->session->id}/talks{$tail}";
    }

    private function abstract(string $title = 'An invented talk', string $status = ConferenceAbstract::PUBLISHED, ?Conference $conference = null, array $authors = ['Ada Example', 'Bo Sample']): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->create(['conference_id' => ($conference ?? $this->conference)->id, 'title' => $title, 'status' => $status, 'authors' => $authors,
            // A fixed byline: the factory's random city could contain a search word of the tests below.
            'byline' => implode(', ', $authors).', Invented University (example)']);

        return $abstract;
    }

    /** @return array<string, mixed> */
    private function talkBody(ConferenceAbstract $abstract, array $override = []): array
    {
        return array_merge(['abstract_id' => $abstract->id, 'room_id' => $this->hallA->id, 'starts' => '13:30', 'ends' => '13:50'], $override);
    }

    /** @return array<string, mixed> */
    private function itemBody(array $override = []): array
    {
        return array_merge(['title' => 'Keynote 1', 'speaker_line' => 'Dr. Invented Speaker (example)', 'room_id' => '', 'starts' => '13:30', 'ends' => '14:00'], $override);
    }

    public function test_the_error_of_a_missing_abstract_is_tied_to_the_list(): void
    {
        $abstract = $this->abstract();
        $html = $this->actingAs($this->team)->from($this->url())->followingRedirects()->post($this->url(), ['abstract_id' => ''] + $this->talkBody($abstract))->assertOk()->getContent();

        $this->assertStringContainsString('id="talk-abstract" tabindex="-1"  aria-describedby="talk-abstract-err"', preg_replace('/ {2,}/', '  ', $html));
        $this->assertSame(1, substr_count($html, 'id="talk-abstract-err"'));
        $this->assertStringContainsString('href="#talk-abstract"', $html);
    }

    public function test_place_an_abstract_in_a_room_with_times_in_the_conference_zone(): void
    {
        $abstract = $this->abstract();

        $this->actingAs($this->team)->post($this->url(), $this->talkBody($abstract))->assertRedirect($this->url());

        $slot = ConferenceSlot::firstOrFail();
        $this->assertSame($abstract->id, $slot->conference_abstract_id);
        $this->assertSame($this->session->id, $slot->conference_session_id);
        $this->assertSame($this->hallA->id, $slot->conference_room_id);
        $this->assertNull($slot->title);
        $this->assertSame('2027-11-09 18:30:00', $slot->starts_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-11-09 18:50:00', $slot->ends_at->utc()->format('Y-m-d H:i:s'));

        // Shown again in the conference's zone.
        $this->actingAs($this->team)->get($this->url())->assertOk()
            ->assertSee('Talks in Parallel session 1')
            ->assertSeeInOrder(['13:30 to 13:50', 'An invented talk', 'Hall A (example)']);
        $this->actingAs($this->team)->get($this->url("/{$slot->id}"))->assertOk()->assertSee('value="13:30"', false)->assertSee('value="13:50"', false);

        $log = ContentLog::where('kind', 'program')->latest('id')->firstOrFail();
        $this->assertSame([ContentLog::SLOT_ADDED, $slot->id, $this->team->id], [$log->action, $log->item_id, $log->actor_id]);
    }

    public function test_an_abstract_cannot_be_placed_twice(): void
    {
        $abstract = $this->abstract();
        $this->actingAs($this->team)->post($this->url(), $this->talkBody($abstract))->assertRedirect();

        $this->actingAs($this->team)->from($this->url())->post($this->url(), $this->talkBody($abstract, ['room_id' => $this->hallB->id, 'starts' => '14:00', 'ends' => '14:20']))
            ->assertRedirect($this->url())->assertSessionHasErrors('abstract_id', null, 'talk');
        $this->assertSame(1, ConferenceSlot::count());

        // The same abstract in another session is refused too.
        $other = $this->makeSession($this->conference, 'Parallel session 2', '2027-11-09 20:00:00', '2027-11-09 21:00:00');
        $this->actingAs($this->team)->from($this->url())->post("{$this->base}/sessions/{$other->id}/talks", $this->talkBody($abstract, ['starts' => '15:00', 'ends' => '15:20']))
            ->assertSessionHasErrors('abstract_id', null, 'talk');
        $this->assertSame(1, ConferenceSlot::count());

        // The database refuses it as well, past the model.
        $this->expectException(UniqueConstraintViolationException::class);
        $this->makeSlot($this->session, $this->hallB, $abstract);
    }

    public function test_the_talk_form_refuses_a_foreign_abstract_a_missing_room_and_bad_times(): void
    {
        $other = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);
        $foreign = $this->abstract('A foreign talk', ConferenceAbstract::PUBLISHED, $other);
        $foreignRoom = $this->makeRoom($other, 'Foreign Hall');
        $abstract = $this->abstract();
        $post = fn (array $body) => $this->actingAs($this->team)->from($this->url())->post($this->url(), $body);

        $post($this->talkBody($foreign))->assertSessionHasErrors('abstract_id', null, 'talk');
        $post(['room_id' => $this->hallA->id, 'starts' => '13:30', 'ends' => '13:50'])->assertSessionHasErrors('abstract_id', null, 'talk');
        $post($this->talkBody($abstract, ['abstract_id' => '99999']))->assertSessionHasErrors('abstract_id', null, 'talk');
        $post($this->talkBody($abstract, ['abstract_id' => 'abc']))->assertSessionHasErrors('abstract_id', null, 'talk');
        $post($this->talkBody($abstract, ['room_id' => '']))->assertSessionHasErrors('room_id', null, 'talk');
        $post($this->talkBody($abstract, ['room_id' => $foreignRoom->id]))->assertSessionHasErrors('room_id', null, 'talk');
        $post($this->talkBody($abstract, ['room_id' => ['x']]))->assertSessionHasErrors('room_id', null, 'talk');
        $post($this->talkBody($abstract, ['starts' => '']))->assertSessionHasErrors('starts', null, 'talk');
        $post($this->talkBody($abstract, ['ends' => '25:00']))->assertSessionHasErrors('ends', null, 'talk');
        $post($this->talkBody($abstract, ['starts' => '14:00', 'ends' => '14:00']))->assertSessionHasErrors('ends', null, 'talk');
        $post($this->talkBody($abstract, ['starts' => '14:00', 'ends' => '13:00']))->assertSessionHasErrors('ends', null, 'talk');
        $this->assertSame(0, ConferenceSlot::count());
    }

    public function test_a_time_that_does_not_exist_is_refused(): void
    {
        // 14 March 2027: the clocks in New York jump from 02:00 to 03:00.
        $session = $this->makeSession($this->conference, 'Early session', '2027-03-14 06:00:00', '2027-03-14 10:00:00');
        $abstract = $this->abstract();

        $this->actingAs($this->team)->from($this->url())->post("{$this->base}/sessions/{$session->id}/talks", $this->talkBody($abstract, ['starts' => '02:30', 'ends' => '03:30']))
            ->assertSessionHasErrors('starts', null, 'talk');
        $this->actingAs($this->team)->from($this->url())->post("{$this->base}/sessions/{$session->id}/talks", $this->talkBody($abstract, ['starts' => '01:30', 'ends' => '02:30']))
            ->assertSessionHasErrors('ends', null, 'talk');
        $this->assertSame(0, ConferenceSlot::count());
    }

    public function test_an_item_without_an_abstract_and_without_a_room(): void
    {
        $this->actingAs($this->team)->post("{$this->base}/sessions/{$this->session->id}/items", $this->itemBody())->assertRedirect($this->url());

        $slot = ConferenceSlot::firstOrFail();
        $this->assertNull($slot->conference_abstract_id);
        $this->assertNull($slot->conference_room_id);
        $this->assertSame('Keynote 1', $slot->title);
        $this->assertSame('Dr. Invented Speaker (example)', $slot->speaker_line);
        $this->actingAs($this->team)->get($this->url())->assertSee('Keynote 1')->assertSee('Every room')->assertSee('Dr. Invented Speaker (example)');

        // A room, an empty speaker line, and a break.
        $this->actingAs($this->team)->post("{$this->base}/sessions/{$this->session->id}/items", $this->itemBody(['title' => 'Coffee', 'speaker_line' => '', 'room_id' => $this->hallB->id, 'starts' => '14:00', 'ends' => '14:10']))->assertRedirect();
        $coffee = ConferenceSlot::where('title', 'Coffee')->firstOrFail();
        $this->assertNull($coffee->speaker_line);
        $this->assertSame($this->hallB->id, $coffee->conference_room_id);
    }

    public function test_an_item_needs_a_title_within_the_limits(): void
    {
        $post = fn (array $body) => $this->actingAs($this->team)->from($this->url())->post("{$this->base}/sessions/{$this->session->id}/items", $body);

        $post($this->itemBody(['title' => '']))->assertSessionHasErrors('title', null, 'item');
        $post($this->itemBody(['title' => str_repeat('a', 401)]))->assertSessionHasErrors('title', null, 'item');
        $post($this->itemBody(['speaker_line' => str_repeat('a', 301)]))->assertSessionHasErrors('speaker_line', null, 'item');
        $post($this->itemBody(['room_id' => '99999']))->assertSessionHasErrors('room_id', null, 'item');
        $post($this->itemBody(['ends' => '13:00']))->assertSessionHasErrors('ends', null, 'item');
        $this->assertSame(0, ConferenceSlot::count());
        $post($this->itemBody(['title' => str_repeat('a', 400), 'speaker_line' => str_repeat('b', 300)]))->assertSessionHasNoErrors();
        $this->assertSame(1, ConferenceSlot::count());
    }

    public function test_the_page_escapes_titles_and_speaker_lines(): void
    {
        $this->actingAs($this->team)->post("{$this->base}/sessions/{$this->session->id}/items", $this->itemBody(['title' => '<script>alert(1)</script>', 'speaker_line' => '<b>x</b>']))->assertRedirect();

        $this->actingAs($this->team)->get($this->url())->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false)->assertDontSee('<b>x</b>', false);
    }

    public function test_warnings_for_an_overlap_in_one_room(): void
    {
        $a = $this->abstract('Talk one');
        $b = $this->abstract('Talk two');
        $c = $this->abstract('Talk three');
        $this->makeSlot($this->session, $this->hallA, $a, '2027-11-09 18:30:00', '2027-11-09 18:50:00');
        $overlap = $this->makeSlot($this->session, $this->hallA, $b, '2027-11-09 18:40:00', '2027-11-09 19:00:00');
        $otherRoom = $this->makeSlot($this->session, $this->hallB, $c, '2027-11-09 18:40:00', '2027-11-09 19:00:00');

        $warnings = ProgramWarnings::forConference($this->conference);
        $this->assertStringContainsString('This overlaps with "Talk one" (13:30 to 13:50, Hall A (example))', $warnings[$overlap->id][0]);
        $this->assertCount(2, array_filter($warnings, fn ($w) => str_contains(implode(' ', $w), 'overlaps')));
        $this->assertArrayNotHasKey($otherRoom->id, $warnings, 'Another room is no clash.');

        $this->actingAs($this->team)->get($this->url())->assertSee('Note: This overlaps with', false)->assertDontSee('Visitors do not see this talk');
        $this->actingAs($this->team)->get($this->base)->assertSee('2 talks or items have a note.');
    }

    public function test_talks_that_only_touch_do_not_overlap_and_an_item_in_every_room_overlaps_all(): void
    {
        $a = $this->abstract('Talk one');
        $b = $this->abstract('Talk two');
        $this->makeSlot($this->session, $this->hallA, $a, '2027-11-09 18:30:00', '2027-11-09 18:50:00');
        $this->makeSlot($this->session, $this->hallA, $b, '2027-11-09 18:50:00', '2027-11-09 19:10:00');
        $this->assertSame([], ProgramWarnings::forConference($this->conference));

        $keynote = $this->makeSlot($this->session, null, null, '2027-11-09 18:45:00', '2027-11-09 19:00:00', 'Keynote');
        $warnings = ProgramWarnings::forConference($this->conference);
        $this->assertCount(3, $warnings);
        $this->assertArrayHasKey($keynote->id, $warnings);
    }

    public function test_warning_for_a_slot_outside_its_session(): void
    {
        $early = $this->makeSlot($this->session, $this->hallA, $this->abstract('Early'), '2027-11-09 18:00:00', '2027-11-09 18:30:00');
        $late = $this->makeSlot($this->session, $this->hallB, $this->abstract('Late'), '2027-11-09 19:30:00', '2027-11-09 19:50:00');
        $inside = $this->makeSlot($this->session, $this->hallA, $this->abstract('Inside'), '2027-11-09 18:25:00', '2027-11-09 19:40:00');
        $inside->forceFill(['starts_at' => '2027-11-09 19:00:00'])->save();

        $warnings = ProgramWarnings::forConference($this->conference);
        $this->assertStringContainsString('outside the times of its session (13:25 to 14:40)', $warnings[$early->id][0]);
        $this->assertStringContainsString('outside the times of its session (13:25 to 14:40)', $warnings[$late->id][0]);
        $this->assertArrayNotHasKey($inside->id, $warnings);

        // Saving through the form works and says so.
        $this->actingAs($this->team)->followingRedirects()->post($this->url(), $this->talkBody($this->abstract('Way late'), ['starts' => '16:00', 'ends' => '16:30', 'room_id' => $this->hallB->id]))
            ->assertSee('Added to the program: Way late.')->assertSee('Note: This is outside the times of its session');
    }

    public function test_warning_for_an_abstract_that_is_not_published(): void
    {
        $draft = $this->abstract('A draft talk', ConferenceAbstract::DRAFT);
        $hidden = $this->abstract('A hidden talk', ConferenceAbstract::HIDDEN);

        $this->actingAs($this->team)->followingRedirects()->post($this->url(), $this->talkBody($draft))
            ->assertSee('Added to the program: A draft talk.')
            ->assertSee('Visitors do not see this talk until its abstract is published.');
        $this->actingAs($this->team)->post($this->url(), $this->talkBody($hidden, ['room_id' => $this->hallB->id]))->assertRedirect();

        $this->actingAs($this->team)->get($this->url()); // shows and clears the message of the last save
        $page = $this->actingAs($this->team)->get($this->url());
        $page->assertSee('A draft talk')->assertSee('Draft')->assertSee('Hidden');
        $this->assertSame(2, substr_count($page->getContent(), 'Note: Visitors do not see this talk until its abstract is published.'));

        // Publishing the abstract removes the note.
        $draft->forceFill(['status' => ConferenceAbstract::PUBLISHED])->save();
        $this->assertSame(1, substr_count($this->actingAs($this->team)->get($this->url())->getContent(), 'Note: Visitors do not see this talk'));
    }

    public function test_the_search_lists_abstracts_without_a_slot_by_title_or_author(): void
    {
        $this->abstract('Streaming and community', ConferenceAbstract::PUBLISHED, null, ['Ada Example']);
        $this->abstract('Tournament prize money', ConferenceAbstract::DRAFT, null, ['Zed Invented']);
        $placed = $this->abstract('Already placed talk');
        $this->makeSlot($this->session, $this->hallA, $placed);
        $this->abstract('Percent 100% talk', ConferenceAbstract::PUBLISHED, null, ['Pat Plain']);

        $all = $this->actingAs($this->team)->get($this->url())->assertOk();
        $all->assertSee('Streaming and community')->assertSee('Tournament prize money')->assertSee('Draft');
        $this->assertStringNotContainsString('value="'.$placed->id.'"', $all->getContent());

        $this->actingAs($this->team)->get($this->url().'?q=prize')->assertSee('Tournament prize money')->assertDontSee('Streaming and community');
        $this->actingAs($this->team)->get($this->url().'?q=ZED')->assertSee('Tournament prize money')->assertDontSee('Streaming and community');
        $this->actingAs($this->team)->get($this->url().'?q=Ada')->assertSee('Streaming and community')->assertDontSee('Tournament prize money');
        $this->actingAs($this->team)->get($this->url().'?q=100%25')->assertSee('Percent 100% talk')->assertDontSee('Streaming and community');
        $this->actingAs($this->team)->get($this->url().'?q=%25')->assertSee('Percent 100% talk')->assertDontSee('Streaming and community');
        $this->actingAs($this->team)->get($this->url().'?q=nothing-matches')->assertSee('No abstract without a place in the program matches.');
        $this->actingAs($this->team)->get($this->url().'?q[]=x')->assertOk()->assertSee('Streaming and community');
    }

    public function test_a_search_never_lists_an_abstract_of_another_conference(): void
    {
        $other = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);
        $this->abstract('A foreign talk', ConferenceAbstract::PUBLISHED, $other);

        $this->actingAs($this->team)->get($this->url())->assertOk()->assertDontSee('A foreign talk')->assertSee('Every abstract of this conference has a place in the program.');
    }

    public function test_the_talk_form_asks_for_a_room_first(): void
    {
        ConferenceRoom::query()->delete();
        $this->abstract();

        $this->actingAs($this->team)->get($this->url())->assertSee('Add a room first.');
    }

    public function test_edit_a_talk_and_an_item(): void
    {
        $talk = $this->makeSlot($this->session, $this->hallA, $this->abstract('Edit me'), '2027-11-09 18:30:00', '2027-11-09 18:50:00');
        $item = $this->makeSlot($this->session, null, null, '2027-11-09 19:00:00', '2027-11-09 19:20:00', 'Old title');

        // A talk takes room and times only; a title in the body is ignored.
        $this->actingAs($this->team)->put($this->url("/{$talk->id}"), ['room_id' => $this->hallB->id, 'starts' => '13:35', 'ends' => '13:55', 'title' => 'Ignored'])->assertRedirect($this->url());
        $talk->refresh();
        $this->assertSame($this->hallB->id, $talk->conference_room_id);
        $this->assertSame('2027-11-09 18:35:00', $talk->starts_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($talk->title);

        // A talk keeps needing a room.
        $this->actingAs($this->team)->from($this->url("/{$talk->id}"))->put($this->url("/{$talk->id}"), ['room_id' => '', 'starts' => '13:35', 'ends' => '13:55'])->assertSessionHasErrors('room_id');

        $this->actingAs($this->team)->put($this->url("/{$item->id}"), ['title' => 'New title', 'speaker_line' => 'Someone (example)', 'room_id' => '', 'starts' => '14:00', 'ends' => '14:30'])->assertRedirect();
        $item->refresh();
        $this->assertSame(['New title', 'Someone (example)'], [$item->title, $item->speaker_line]);
        $this->actingAs($this->team)->from($this->url("/{$item->id}"))->put($this->url("/{$item->id}"), ['title' => '', 'room_id' => '', 'starts' => '14:00', 'ends' => '14:30'])->assertSessionHasErrors('title');

        $this->assertSame(2, ContentLog::where('action', ContentLog::SLOT_EDITED)->count());
        $this->actingAs($this->team)->get($this->url("/{$item->id}"))->assertSee('Edit New title')->assertSee('Speaker line');
        $this->actingAs($this->team)->get($this->url("/{$talk->id}"))->assertDontSee('Speaker line');
    }

    public function test_remove_a_talk_keeps_the_abstract(): void
    {
        $abstract = $this->abstract('Remove me');
        $slot = $this->makeSlot($this->session, $this->hallA, $abstract);

        $this->actingAs($this->team)->followingRedirects()->delete($this->url("/{$slot->id}"))->assertSee('Removed from the program: Remove me. The abstract stays.');
        $this->assertSame(0, ConferenceSlot::count());
        $this->assertNotNull($abstract->fresh());
        $log = ContentLog::where('action', ContentLog::SLOT_REMOVED)->firstOrFail();
        $this->assertSame($slot->id, $log->item_id);
        // The abstract can be placed again.
        $this->actingAs($this->team)->post($this->url(), $this->talkBody($abstract))->assertSessionHasNoErrors();
        $this->assertSame(1, ConferenceSlot::count());
    }

    public function test_log_lines_hold_ids_only(): void
    {
        $abstract = $this->abstract('Secret talk title');
        $this->actingAs($this->team)->post($this->url(), $this->talkBody($abstract));
        $this->actingAs($this->team)->post("{$this->base}/sessions/{$this->session->id}/items", $this->itemBody(['title' => 'Secret keynote', 'speaker_line' => 'Secret Speaker']));
        $this->actingAs($this->team)->post("{$this->base}/publish");

        $rows = ContentLog::where('kind', 'program')->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $text = LogLines::describe('content', $row);
            $this->assertStringNotContainsString('Secret', $text);
            $this->assertStringNotContainsString($abstract->title, json_encode($row->getAttributes()));
        }
        $this->assertStringContainsString('Added program talk or item', LogLines::describe('content', $rows[0]));
        $this->assertSame('Published the program of conference '.$this->conference->id, LogLines::describe('content', $rows[2]));
    }

    public function test_publish_the_program_once_and_take_it_offline(): void
    {
        $this->assertNull($this->conference->program_published_at);
        $this->actingAs($this->team)->get($this->base)->assertSee('The program is not public yet.')->assertSee('Publish the program')->assertDontSee('Take the program offline');

        $this->actingAs($this->team)->followingRedirects()->post("{$this->base}/publish")->assertSee('The program is public. Changes show at once.')->assertSee('Take the program offline');
        $first = $this->conference->fresh()->program_published_at;
        $this->assertNotNull($first);
        $this->assertTrue($this->conference->fresh()->programIsPublished());

        // Pressing it again changes nothing and writes no second line.
        $this->travel(2)->hours();
        $this->actingAs($this->team)->followingRedirects()->post("{$this->base}/publish")->assertSee('The program is public already.');
        $this->assertTrue($first->equalTo($this->conference->fresh()->program_published_at));
        $this->assertSame(1, ContentLog::where('action', ContentLog::PUBLISHED)->where('kind', 'program')->count());

        // Changes after publishing need no second press.
        $this->actingAs($this->team)->post($this->url(), $this->talkBody($this->abstract()))->assertSessionHasNoErrors();
        $this->assertTrue($this->conference->fresh()->programIsPublished());

        $this->actingAs($this->team)->followingRedirects()->post("{$this->base}/offline")->assertSee('The program is not public now.')->assertSee('The program is not public yet.');
        $this->assertNull($this->conference->fresh()->program_published_at);
        $this->assertSame(1, ConferenceSlot::count(), 'Taking it offline keeps the talks.');
        $log = ContentLog::where('action', ContentLog::HIDDEN)->firstOrFail();
        $this->assertSame([$this->conference->id, 'program', $this->team->id], [$log->item_id, $log->kind, $log->actor_id]);
        $this->assertSame('Took the program of conference '.$this->conference->id.' offline', LogLines::describe('content', $log));

        // Offline twice writes nothing; publishing again works.
        $this->actingAs($this->team)->followingRedirects()->post("{$this->base}/offline")->assertSee('The program is not public yet.');
        $this->assertSame(1, ContentLog::where('action', ContentLog::HIDDEN)->count());
        $this->actingAs($this->team)->post("{$this->base}/publish");
        $this->assertTrue($this->conference->fresh()->programIsPublished());
    }

    public function test_publishing_one_conference_does_not_touch_another(): void
    {
        $other = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);
        $this->actingAs($this->team)->post("{$this->base}/publish");
        $this->assertNull($other->fresh()->program_published_at);
    }

    public function test_a_draft_conference_says_that_nothing_is_public_yet(): void
    {
        $this->conference->forceFill(['status' => Conference::DRAFT])->save();
        $this->actingAs($this->team)->get($this->base)->assertSee('The conference itself is still a draft, so nothing is public yet.');
    }

    public function test_the_session_list_shows_the_talk_count_and_a_link(): void
    {
        $this->makeSlot($this->session, $this->hallA, $this->abstract());
        $this->makeSlot($this->session, null, null, '2027-11-09 19:00:00', '2027-11-09 19:20:00', 'Coffee');

        $this->actingAs($this->team)->get($this->base)->assertSee('2 talks')->assertSee($this->url(), false);
    }

    public function test_removing_a_session_removes_its_slots_and_keeps_the_abstracts(): void
    {
        $abstract = $this->abstract();
        $this->makeSlot($this->session, $this->hallA, $abstract);

        $this->actingAs($this->team)->delete("{$this->base}/sessions/{$this->session->id}")->assertRedirect($this->base);
        $this->assertSame(0, ConferenceSlot::count());
        $this->assertNotNull($abstract->fresh());
        $this->assertSame(0, ConferenceRoom::find($this->hallA->id)->talkCount());
    }

    public function test_deleting_an_abstract_removes_its_slot(): void
    {
        $abstract = $this->abstract('Delete me');
        $slot = $this->makeSlot($this->session, $this->hallA, $abstract);
        $keep = $this->makeSlot($this->session, null, null, '2027-11-09 19:00:00', '2027-11-09 19:20:00', 'Coffee');
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)
            ->delete("/admin/conference/ernc27/abstracts/{$abstract->id}")->assertRedirect();

        $this->assertNull(ConferenceAbstract::find($abstract->id));
        $this->assertNull(ConferenceSlot::find($slot->id));
        $this->assertNotNull(ConferenceSlot::find($keep->id));
        // The agenda rows of a slot go by the foreign key that R4-14 adds with its table.
    }

    public function test_the_conference_tab_has_a_program_card_for_the_newest_conference(): void
    {
        Conference::factory()->upcoming()->create(['slug' => 'ernc29', 'name' => 'ERNC29', 'start_date' => '2028-11-09', 'end_date' => '2028-11-11']);

        $this->actingAs($this->team)->get('/admin/conference')->assertOk()
            ->assertSee('Place the accepted abstracts into sessions and halls. The result is the program page.')
            ->assertSee('Build the program')
            ->assertSee('/admin/conference/ernc29/program', false);
    }

    public function test_the_program_page_shows_no_warning_card_for_a_clean_program(): void
    {
        $this->actingAs($this->team)->get($this->base)->assertDontSee('Notes on the program');
    }

    public function test_the_database_refuses_to_delete_a_room_that_holds_a_talk(): void
    {
        $this->makeSlot($this->session, $this->hallA);

        $this->expectException(QueryException::class);
        $this->hallA->delete();
    }

    public function test_a_repeated_hour_when_clocks_go_back_is_taken_as_the_first_one(): void
    {
        // 7 November 2027, New York: 01:00 to 02:00 happens twice. 01:30 is stored as the first, 05:30 UTC.
        $session = $this->makeSession($this->conference, 'Night session (example)', '2027-11-07 05:00:00', '2027-11-07 08:00:00');
        $abstract = $this->abstract('A talk at the clock change');

        $this->actingAs($this->team)->post("{$this->base}/sessions/{$session->id}/talks", $this->talkBody($abstract, ['starts' => '01:30', 'ends' => '01:50']))->assertSessionHasNoErrors();

        $slot = ConferenceSlot::where('conference_abstract_id', $abstract->id)->firstOrFail();
        $this->assertSame('2027-11-07 05:30:00', $slot->starts_at->utc()->format('Y-m-d H:i:s'));
    }

    /** R4-40 */
    public function test_an_old_page_does_not_move_a_talk_back(): void
    {
        $talk = $this->makeSlot($this->session, $this->hallA, $this->abstract(), '2027-11-09 18:30:00', '2027-11-09 18:50:00');
        $url = $this->url("/{$talk->id}");
        $page = $this->actingAs($this->team)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->put($url, ['room_id' => $this->hallB->id, 'starts' => '13:40', 'ends' => '14:00', 'seen' => $m[1]])->assertSessionHasNoErrors();

        $this->put($url, ['room_id' => $this->hallA->id, 'starts' => '13:30', 'ends' => '13:50', 'seen' => $m[1]])->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        $this->assertSame($this->hallB->id, $talk->fresh()->conference_room_id);
        $this->assertSame('18:40', $talk->fresh()->starts_at->utc()->format('H:i'));
    }
}
