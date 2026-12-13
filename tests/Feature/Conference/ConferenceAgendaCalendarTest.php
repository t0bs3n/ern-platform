<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\ChecksIcs;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-16: the content of the calendar file of an agenda. Invented data only; "today" is pinned (1 November 2027, 12:00 UTC). */
class ConferenceAgendaCalendarTest extends TestCase
{
    use ChecksIcs;
    use MakesAgenda;
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAgenda();
        $this->conference->forceFill(['place' => 'Raleigh, NC'])->save();
        $this->member = User::factory()->create();
    }

    private function fileUrl(?Conference $conference = null): string
    {
        return '/conferences/'.($conference ?? $this->conference)->slug.'/agenda.ics';
    }

    private function guestFile(mixed $ids, ?Conference $conference = null)
    {
        $this->app->instance('env', 'staging');

        return $this->withSession(['_token' => 'token'])->post($this->fileUrl($conference), ['ids' => $ids, '_token' => 'token']);
    }

    private function memberFile(?User $member = null): string
    {
        return $this->actingAs($member ?? $this->member)->get($this->fileUrl())->assertOk()->getContent();
    }

    public function test_a_member_gets_a_valid_file_in_the_conference_zone(): void
    {
        $slot = $this->talk('Invented talk A');
        $this->inAgenda($this->member, $slot);

        $ics = $this->memberFile();

        $this->assertValidIcs($ics);
        $this->assertStringContainsString("DTSTART;TZID=America/New_York:20271109T091000\r\n", $ics);
        $this->assertStringContainsString("DTEND;TZID=America/New_York:20271109T093000\r\n", $ics);
        $this->assertStringContainsString("TZID:America/New_York\r\n", $ics);
        $this->assertStringContainsString("TZOFFSETTO:-0500\r\n", $ics);
        $this->assertStringContainsString("DTSTAMP:20271101T120000Z\r\n", $ics);
        $this->assertStringNotContainsString("\nDTSTART:20271109", $ics);
        $this->assertStringNotContainsString('DTSTART;VALUE=DATE', $ics);
    }

    public function test_one_event_per_agenda_slot_in_order_with_title_room_place_and_link(): void
    {
        $later = $this->talk('Invented later talk', '2027-11-09 16:00:00', '2027-11-09 16:20:00', $this->hallB);
        $keynote = $this->item('Invented keynote (example)', '2027-11-09 14:00:00', '2027-11-09 14:10:00');
        $early = $this->talk('Invented early talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallA);
        $notChosen = $this->talk('Invented unchosen talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $this->inAgenda($this->member, $later, $early, $keynote);

        $ics = $this->memberFile();
        $lines = $this->icsLines($ics);

        $this->assertValidIcs($ics);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringNotContainsString('unchosen', $ics);
        $summaries = array_values(array_filter($lines, fn ($l) => str_starts_with($l, 'SUMMARY:')));
        $this->assertSame(['SUMMARY:EXCONFAG: Invented keynote (example)', 'SUMMARY:EXCONFAG: Invented early talk', 'SUMMARY:EXCONFAG: Invented later talk'], $summaries);
        $this->assertContains('LOCATION:Hall A (example)\\, Raleigh\\, NC', $lines);
        $this->assertContains('LOCATION:Hall B (example)\\, Raleigh\\, NC', $lines);
        $this->assertContains('LOCATION:Raleigh\\, NC', $lines);
        $this->assertContains('URL:'.route('conferences.abstract', ['exconfag', $early->conference_abstract_id]), $lines);
        $this->assertContains('URL:'.route('conferences.show', [$this->conference, 'program']).'?day=2027-11-09#slot-'.$keynote->id, $lines);
        $this->assertContains('CATEGORIES:Conference', $lines);
        $this->assertNotContains('UID:conference-slot-'.$notChosen->id.'@'.parse_url((string) config('app.url'), PHP_URL_HOST), $lines);
    }

    public function test_the_uid_is_stable_and_the_same_for_member_and_guest(): void
    {
        $slot = $this->talk('Invented talk A');
        $this->inAgenda($this->member, $slot);
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'esportsresearch.net';
        $uid = 'UID:conference-slot-'.$slot->id.'@'.$host;

        $this->assertContains($uid, $this->icsLines($this->memberFile()));
        $this->assertContains($uid, $this->icsLines($this->memberFile()));
        $this->assertContains($uid, $this->icsLines($this->guestFile([$slot->id])->assertOk()->getContent()));
        foreach ($this->icsLines($this->memberFile()) as $line) {
            if (str_starts_with($line, 'UID:')) {
                $this->assertMatchesRegularExpression('/^UID:conference-slot-\d+@[a-z0-9.-]+$/', $line);
            }
        }
    }

    public function test_no_name_goes_into_the_file(): void
    {
        $this->member->forceFill(['first_name' => 'Invented Member', 'last_name' => 'Rook', 'email' => 'rook.invented@example.test'])->save();
        $abstract = $this->makeAbstractFor($this->conference, 'Invented talk A');
        DB::table('conference_abstracts')->where('id', $abstract->id)->update(['byline' => 'Invented Author Zed', 'authors' => json_encode([['name' => 'Invented Author Zed']])]);
        $slot = $this->makeSlot($this->session, $this->hallA, $abstract, '2027-11-09 14:10:00', '2027-11-09 14:30:00');
        $item = $this->item('Invented panel (example)', '2027-11-09 15:00:00', '2027-11-09 15:30:00');
        DB::table('conference_slots')->where('id', $item->id)->update(['speaker_line' => 'Invented Speaker Quill']);
        $this->inAgenda($this->member, $slot, $item);

        foreach ([$this->memberFile(), $this->guestFile([$slot->id, $item->id])->assertOk()->getContent()] as $ics) {
            foreach (['Zed', 'Quill', 'Rook', 'rook.invented', 'Invented Author', 'Invented Speaker'] as $name) {
                $this->assertStringNotContainsString($name, $ics, $name);
            }
            foreach (['ORGANIZER', 'ATTENDEE', 'CONTACT', 'DESCRIPTION', 'X-WR-CALNAME', 'VALARM'] as $property) {
                $this->assertStringNotContainsString($property, $ics, $property);
            }
        }
        $this->actingAs($this->member)->get($this->fileUrl())->assertHeader('Content-Disposition', 'attachment; filename="exconfag-agenda.ics"');
    }

    public function test_titles_and_rooms_are_escaped_and_long_lines_fold_without_splitting_a_character(): void
    {
        $this->makeRoom($this->conference, 'Hall; C, "East"\\ (example)', 3);
        $room = $this->conference->rooms()->where('name', 'like', 'Hall; C%')->firstOrFail();
        $long = 'Invented talk, with; a backslash \\ and'."\n".'a break'."\x07".' and ünïcödé 日本語の長いタイトルです '.str_repeat('Ünï日本', 12);
        $slot = $this->talk($long, '2027-11-09 14:10:00', '2027-11-09 14:30:00', $room);
        $this->inAgenda($this->member, $slot);

        $ics = $this->memberFile();

        $this->assertValidIcs($ics);
        $lines = $this->icsLines($ics);
        $summary = array_values(array_filter($lines, fn ($l) => str_starts_with($l, 'SUMMARY:')))[0];
        $this->assertStringContainsString('Invented talk\\, with\; a backslash \\\\ and\\na break and ünïcödé', $summary);
        $this->assertStringNotContainsString("\x07", $ics);
        $this->assertContains('LOCATION:Hall\; C\\, "East"\\\\ (example)\\, Raleigh\\, NC', $lines);
        $this->assertGreaterThan(75, strlen($summary));
        $this->assertStringContainsString("\r\n ", $ics);
    }

    public function test_local_times_hold_across_the_clock_change(): void
    {
        // 6 November 2027, 09:00 New York is UTC-4 (13:00 UTC); 8 November, 09:00 is UTC-5 (14:00 UTC): the clocks went back on 7 November.
        $before = $this->talk('Invented talk before', '2027-11-06 13:00:00', '2027-11-06 13:20:00');
        $after = $this->talk('Invented talk after', '2027-11-08 14:00:00', '2027-11-08 14:20:00');
        $this->inAgenda($this->member, $before, $after);

        $ics = $this->memberFile();

        $this->assertValidIcs($ics);
        $this->assertStringContainsString("DTSTART;TZID=America/New_York:20271106T090000\r\n", $ics);
        $this->assertStringContainsString("DTSTART;TZID=America/New_York:20271108T090000\r\n", $ics);
        $this->assertStringContainsString("TZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\n", $ics);
    }

    public function test_only_public_slots_are_in_the_file(): void
    {
        $public = $this->talk('Invented public talk');
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00', null, null, ConferenceAbstract::HIDDEN);
        $draft = $this->talk('Invented draft talk', '2027-11-09 15:30:00', '2027-11-09 15:50:00', null, null, ConferenceAbstract::DRAFT);
        $break = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $break->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $coffee = $this->item('Invented coffee (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $break);
        $other = $this->makeAgendaConference('exother');
        $otherSession = $this->makeSession($other, 'Other session', '2027-11-09 14:00:00', '2027-11-09 17:00:00');
        $foreign = $this->talk('Invented foreign talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->makeRoom($other, 'Hall X (example)', 1), $otherSession, ConferenceAbstract::PUBLISHED, $other);
        // Rows put in by hand (the page cannot add them).
        $this->inAgenda($this->member, $public, $hidden, $draft, $coffee, $foreign);

        $ics = $this->memberFile();

        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('Invented public talk', $ics);
        foreach (['hidden', 'draft', 'coffee', 'foreign'] as $word) {
            $this->assertStringNotContainsString($word, $ics, $word);
        }
    }

    public function test_another_members_agenda_never_appears(): void
    {
        $mine = $this->talk('Invented my talk');
        $theirs = $this->talk('Invented their talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $other = User::factory()->create();
        $this->inAgenda($this->member, $mine);
        $this->inAgenda($other, $theirs);

        $this->assertStringNotContainsString('their talk', $this->memberFile());
        $this->assertStringNotContainsString('my talk', $this->memberFile($other));
    }

    public function test_a_user_id_in_the_query_is_ignored(): void
    {
        $mine = $this->talk('Invented my talk');
        $theirs = $this->talk('Invented their talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $other = User::factory()->create();
        $this->inAgenda($this->member, $mine);
        $this->inAgenda($other, $theirs);

        $ics = $this->actingAs($this->member)->get($this->fileUrl().'?user_id='.$other->id.'&user='.$other->id.'&member='.$other->id)->assertOk()->getContent();

        $this->assertStringContainsString('my talk', $ics);
        $this->assertStringNotContainsString('their talk', $ics);
    }

    public function test_an_empty_member_agenda_redirects_with_the_message(): void
    {
        $this->talk('Invented talk A');

        $this->actingAs($this->member)->get($this->fileUrl())
            ->assertRedirect($this->programUrl('?mine=1'))
            ->assertSessionHas('agenda_calendar_status', 'There is nothing in your agenda to add to your calendar.');
        $this->actingAs($this->member)->followingRedirects()->get($this->fileUrl())
            ->assertOk()->assertSee('There is nothing in your agenda to add to your calendar.');
    }

    public function test_the_member_and_guest_files_carry_the_headers(): void
    {
        $slot = $this->talk('Invented talk A');
        $this->inAgenda($this->member, $slot);

        foreach ([$this->actingAs($this->member)->get($this->fileUrl()), $this->guestFile([$slot->id])] as $response) {
            $response->assertOk()
                ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')
                ->assertHeader('Content-Disposition', 'attachment; filename="exconfag-agenda.ics"')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_a_guest_gets_a_file_of_the_posted_public_slots(): void
    {
        $a = $this->talk('Invented talk A');
        $b = $this->item('Invented keynote (example)', '2027-11-09 13:00:00', '2027-11-09 13:30:00');
        $notSent = $this->talk('Invented unsent talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00');

        $ics = $this->guestFile([$a->id, $b->id, $a->id])->assertOk()->getContent();

        $this->assertValidIcs($ics);
        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('Invented keynote (example)', $ics);
        $this->assertStringNotContainsString('unsent', $ics);
        $this->assertLessThan(strpos($ics, 'Invented talk A'), strpos($ics, 'Invented keynote'));
    }

    public function test_unknown_hidden_break_and_foreign_ids_are_left_out_alike(): void
    {
        $public = $this->talk('Invented public talk');
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00', null, null, ConferenceAbstract::HIDDEN);
        $break = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $break->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $coffee = $this->item('Invented coffee (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $break);
        $other = $this->makeAgendaConference('exother');
        $foreign = $this->talk('Invented foreign talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->makeRoom($other, 'Hall X (example)', 1), $this->makeSession($other), ConferenceAbstract::PUBLISHED, $other);

        $ics = $this->guestFile([$public->id, $hidden->id, $coffee->id, $foreign->id, 999999])->assertOk()->getContent();

        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
        foreach (['hidden', 'coffee', 'foreign'] as $word) {
            $this->assertStringNotContainsString($word, $ics, $word);
        }
        // Only left-out ids: the same answer as no ids.
        $this->guestFile([$hidden->id, $coffee->id, $foreign->id, 999999])->assertRedirect($this->programUrl())
            ->assertSessionHas('agenda_calendar_status', 'There is nothing in your agenda to add to your calendar.');
    }

    public function test_a_guest_post_without_usable_ids_redirects_with_the_message(): void
    {
        $this->talk('Invented talk A');

        foreach ([null, [], 'abc', ['x' => 1], ['abc'], [0], [-1], [1.5]] as $ids) {
            $this->guestFile($ids === null ? [] : $ids)->assertRedirect($this->programUrl())
                ->assertSessionHas('agenda_calendar_status', 'There is nothing in your agenda to add to your calendar.');
        }
    }

    public function test_a_refused_guest_body_keeps_no_old_input(): void
    {
        $this->talk('Invented talk A');

        foreach (['abc', ['k' => 5], range(1, 201), [0], ['abc']] as $ids) {
            $response = $this->guestFile($ids)->assertRedirect($this->programUrl());
            $this->assertNull(session('_old_input'));
            $this->assertFalse($response->getSession()->has('ids'));
            $this->assertFalse($response->getSession()->has('_old_input'));
            $this->assertStringNotContainsString('"ids"', json_encode($response->getSession()->all()));
        }
    }

    public function test_downloads_store_and_log_nothing(): void
    {
        $slot = $this->talk('Invented talk A');
        $this->inAgenda($this->member, $slot);
        $before = DB::table('conference_agenda_items')->get()->all();
        Log::spy();

        $this->memberFile();
        $guest = $this->guestFile([$slot->id, 999999])->assertOk();
        $this->guestFile('abc');

        $this->assertEquals($before, DB::table('conference_agenda_items')->get()->all());
        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        Log::shouldNotHaveReceived('log');
        $this->assertSame([config('session.cookie')], array_map(fn ($c) => $c->getName(), $guest->headers->getCookies()));
    }

    public function test_a_member_post_to_the_guest_address_reads_no_account_rows(): void
    {
        $mine = $this->talk('Invented my talk');
        $sent = $this->talk('Invented sent talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $this->inAgenda($this->member, $mine);
        $this->app->instance('env', 'staging');

        $ics = $this->actingAs($this->member)->withSession(['_token' => 'token'])
            ->post($this->fileUrl(), ['ids' => [$sent->id], '_token' => 'token', 'user_id' => $this->member->id])->assertOk()->getContent();

        $this->assertStringContainsString('sent talk', $ics);
        $this->assertStringNotContainsString('my talk', $ics);
    }

    public function test_the_download_is_not_kept_as_the_previous_address(): void
    {
        $slot = $this->talk('Invented talk A');
        $this->inAgenda($this->member, $slot);

        $this->actingAs($this->member)->withSession(['_previous' => ['url' => 'http://localhost/conferences/exconfag/program']])->get($this->fileUrl())->assertOk();

        $this->assertSame('http://localhost/conferences/exconfag/program', session('_previous.url'));
    }

    public function test_slots_that_start_together_keep_the_order_of_their_ids(): void
    {
        $a = $this->talk('Invented talk A', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallA);
        $b = $this->talk('Invented talk B', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallB);
        $this->inAgenda($this->member, $b, $a);

        $ics = $this->memberFile();

        $this->assertLessThan(strpos($ics, 'Invented talk B'), strpos($ics, 'Invented talk A'));
    }

    public function test_a_member_sees_the_calendar_link_in_the_agenda_line(): void
    {
        $slot = $this->talk('Invented talk A');
        $link = '<a class="btn btn-outline x-btn-sm" href="'.route('conferences.agenda.ics', 'exconfag').'?day=2027-11-09">Add my agenda to my calendar</a>';

        $empty = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent();
        $this->assertStringContainsString($link, $empty);
        $this->assertMatchesRegularExpression('/data-agenda-line\s+hidden/', $empty);

        $this->inAgenda($this->member, $slot);
        foreach (['', '?mine=1'] as $query) {
            $html = $this->actingAs($this->member)->get($this->programUrl($query))->assertOk()->getContent();
            $this->assertStringContainsString($link, $html);
            $this->assertStringContainsString('The file does not change when the program changes. Download it again after a change.', $html);
            $this->assertDoesNotMatchRegularExpression('/data-agenda-line\s+hidden/', $html);
        }
    }

    public function test_no_calendar_controls_when_closed_or_without_member_area(): void
    {
        $slot = $this->talk('Invented talk A');
        $this->inAgenda($this->member, $slot);

        $this->assertStringNotContainsString('agenda.ics', $this->actingAs($this->noRole())->get($this->programUrl())->assertOk()->getContent());
        $this->travelTo('2028-02-10 12:00:00');
        $this->assertStringNotContainsString('agenda.ics', $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent());
        auth()->logout();
        $this->assertStringNotContainsString('agenda.ics', $this->get($this->programUrl())->assertOk()->getContent());
    }

    public function test_the_calendar_controls_are_only_on_the_program_tab(): void
    {
        $this->talk('Invented talk A');

        $this->assertStringNotContainsString('agenda.ics', $this->actingAs($this->member)->get('/members')->assertOk()->getContent());
        $this->assertStringNotContainsString('agenda.ics', $this->get('/conferences/exconfag')->assertOk()->getContent());
    }

    public function test_the_nothing_to_add_redirect_keeps_a_valid_day_and_the_mine_flag(): void
    {
        $this->talk('Invented talk A');
        $second = $this->makeSession($this->conference, 'Parallel session 2', '2027-11-10 14:00:00', '2027-11-10 17:00:00');
        $this->talk('Invented talk B', '2027-11-10 14:10:00', '2027-11-10 14:30:00', null, $second);
        $message = 'There is nothing in your agenda to add to your calendar.';
        $this->app->instance('env', 'staging');
        $post = fn (array $body) => $this->withSession(['_token' => 'token'])->post($this->fileUrl(), $body + ['_token' => 'token']);

        $post(['ids' => [], 'day' => '2027-11-10', 'mine' => '1'])->assertRedirect($this->programUrl('?day=2027-11-10&mine=1'))->assertSessionHas('agenda_calendar_status', $message);
        $post(['ids' => [], 'day' => '2027-11-10'])->assertRedirect($this->programUrl('?day=2027-11-10'));
        $post(['ids' => [], 'day' => '2031-01-01', 'mine' => 'yes'])->assertRedirect($this->programUrl());
        $post(['ids' => [], 'day' => ['x'], 'mine' => ['1']])->assertRedirect($this->programUrl());
        $post(['ids' => ['abc'], 'day' => '2027-11-10', 'mine' => '1'])->assertRedirect($this->programUrl('?day=2027-11-10&mine=1'));

        $this->actingAs($this->member)->get($this->fileUrl().'?day=2027-11-10')->assertRedirect($this->programUrl('?day=2027-11-10&mine=1'));
        $this->actingAs($this->member)->get($this->fileUrl().'?day=bogus')->assertRedirect($this->programUrl('?mine=1'));
        // The Referer header is never read.
        $this->actingAs($this->member)->get($this->fileUrl(), ['Referer' => 'http://localhost/conferences/exconfag/program?day=2027-11-10'])->assertRedirect($this->programUrl('?mine=1'));
    }

    public function test_the_guest_form_carries_the_day_and_the_mine_flag_but_no_ids(): void
    {
        $this->talk('Invented talk A');

        $html = $this->get($this->programUrl('?day=2027-11-09&mine=1'))->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="day" value="2027-11-09">', $html);
        $this->assertStringContainsString('<input type="hidden" name="mine" value="1">', $html);
        $this->assertStringNotContainsString('ids[]', $html);
        $this->assertStringNotContainsString('name="mine"', $this->get($this->programUrl())->getContent());
    }
}
