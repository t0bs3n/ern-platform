<?php

namespace Tests\Feature\Conference;

use App\Conference\MemberAgenda;
use App\Members\AnonymizeMember;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-14: the personal agenda of a member: add, remove, "My agenda", the clash notice, the tile, the download. Invented data only. */
class ConferenceAgendaTest extends TestCase
{
    use MakesAgenda;
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAgenda();
        $this->member = User::factory()->create();
    }

    public function test_a_member_adds_a_talk_and_is_redirected_to_its_day_and_anchor(): void
    {
        // 22:30 in New York on 9 November is already 10 November in UTC: the day is the conference's day.
        $late = $this->makeSession($this->conference, 'Late session (example)', '2027-11-10 03:00:00', '2027-11-10 04:00:00');
        $slot = $this->talk('Invented late talk', '2027-11-10 03:30:00', '2027-11-10 03:50:00', $this->hallA, $late);

        $this->actingAs($this->member)->post($this->agendaUrl($slot))
            ->assertRedirect(route('conferences.show', [$this->conference, 'program']).'?day=2027-11-09#slot-'.$slot->id);
        $this->assertSame(1, $this->agendaCount($this->member));

        $this->actingAs($this->member)->followingRedirects()->post($this->agendaUrl($slot))
            ->assertSee('Added to your agenda.');
    }

    public function test_a_member_removes_a_talk(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);

        $this->actingAs($this->member)->delete($this->agendaUrl($slot))
            ->assertRedirect(route('conferences.show', [$this->conference, 'program']).'?day=2027-11-09#slot-'.$slot->id);
        $this->assertSame(0, $this->agendaCount());

        $this->inAgenda($this->member, $slot);
        $this->actingAs($this->member)->followingRedirects()->delete($this->agendaUrl($slot))->assertSee('Removed from your agenda.');
    }

    public function test_adding_twice_keeps_one_row(): void
    {
        $slot = $this->talk('Invented talk');
        $this->actingAs($this->member)->post($this->agendaUrl($slot));
        $this->actingAs($this->member)->followingRedirects()->post($this->agendaUrl($slot))->assertSee('Added to your agenda.');

        $this->assertSame(1, $this->agendaCount());
    }

    public function test_the_mine_flag_is_kept_in_the_redirect(): void
    {
        $slot = $this->talk('Invented talk');

        $this->actingAs($this->member)->post($this->agendaUrl($slot), ['mine' => '1'])
            ->assertRedirect(route('conferences.show', [$this->conference, 'program']).'?day=2027-11-09&mine=1#slot-'.$slot->id);
        // Any other value is dropped.
        $this->actingAs($this->member)->post($this->agendaUrl($slot), ['mine' => 'yes'])
            ->assertRedirect(route('conferences.show', [$this->conference, 'program']).'?day=2027-11-09#slot-'.$slot->id);
    }

    public function test_json_answer_has_state_count_and_clashes_and_no_redirect(): void
    {
        $one = $this->talk('Invented talk one', '2027-11-09 14:10:00', '2027-11-09 14:40:00', $this->hallA);
        $two = $this->talk('Invented talk two', '2027-11-09 14:30:00', '2027-11-09 15:00:00', $this->hallB);

        $this->actingAs($this->member)->postJson($this->agendaUrl($one))
            ->assertOk()->assertHeader('Cache-Control')
            ->assertExactJson(['state' => 'added', 'pressed' => true, 'count' => 1, 'message' => 'Added to your agenda.', 'clashes' => [], 'more' => 0]);

        $answer = $this->actingAs($this->member)->postJson($this->agendaUrl($two))->assertOk()->json();
        $this->assertSame(2, $answer['count']);
        $this->assertSame([[
            ['title' => 'Invented talk one', 'time' => '09:10', 'utc' => '2027-11-09T14:10:00Z', 'room' => 'Hall A (example)'],
            ['title' => 'Invented talk two', 'time' => '09:30', 'utc' => '2027-11-09T14:30:00Z', 'room' => 'Hall B (example)'],
        ]], $answer['clashes']);
        $this->assertStringContainsString('no-store', (string) $this->actingAs($this->member)->postJson($this->agendaUrl($two))->headers->get('Cache-Control'));

        $removed = $this->actingAs($this->member)->deleteJson($this->agendaUrl($two))->assertOk()->json();
        $this->assertSame(['state' => 'removed', 'pressed' => false, 'count' => 1, 'message' => 'Removed from your agenda.', 'clashes' => [], 'more' => 0], $removed);
    }

    public function test_the_limit_of_200_per_conference(): void
    {
        $rows = [];
        for ($i = 1; $i <= 200; $i++) {
            $rows[] = ['conference_session_id' => $this->session->id, 'title' => 'Invented item '.$i, 'starts_at' => '2027-11-09 14:00:00', 'ends_at' => '2027-11-09 14:10:00', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('conference_slots')->insert($rows);
        foreach (DB::table('conference_slots')->pluck('id') as $id) {
            DB::table('conference_agenda_items')->insert(['user_id' => $this->member->id, 'conference_slot_id' => $id, 'created_at' => now()]);
        }
        $extra = $this->talk('Invented talk 201');

        $this->actingAs($this->member)->followingRedirects()->post($this->agendaUrl($extra))
            ->assertSee('Your agenda for EXCONFAG is full at 200 talks. Remove one to add another.');
        $this->assertSame(200, $this->agendaCount());
        $json = $this->actingAs($this->member)->postJson($this->agendaUrl($extra))->assertOk()->json();
        $this->assertSame(['full', false, 200], [$json['state'], $json['pressed'], $json['count']]);

        // A talk of another conference still goes in.
        $other = $this->makeAgendaConference('exconfag2', Conference::UPCOMING, '2027-12-01', '2027-12-03');
        $otherSession = $this->makeSession($other, 'Other session (example)', '2027-12-01 15:00:00', '2027-12-01 16:00:00');
        $otherSlot = $this->talk('Invented other talk', '2027-12-01 15:00:00', '2027-12-01 15:20:00', $this->makeRoom($other), $otherSession, ConferenceAbstract::PUBLISHED, $other);
        $this->actingAs($this->member)->post($this->agendaUrl($otherSlot, $other))->assertRedirect();
        $this->assertSame(201, $this->agendaCount());
        // Removing one makes room again.
        $first = DB::table('conference_agenda_items')->where('conference_slot_id', '!=', $otherSlot->id)->value('conference_slot_id');
        $this->actingAs($this->member)->delete('/conferences/exconfag/agenda/'.$first)->assertRedirect();
        $this->actingAs($this->member)->post($this->agendaUrl($extra))->assertRedirect();
        $this->assertSame(201, $this->agendaCount());
    }

    public function test_rows_of_slots_no_longer_public_do_not_count_toward_the_limit_or_the_chip(): void
    {
        $public = [];
        for ($i = 1; $i <= 199; $i++) {
            $public[] = ['conference_session_id' => $this->session->id, 'title' => 'Invented item '.$i, 'starts_at' => '2027-11-09 14:00:00', 'ends_at' => '2027-11-09 14:10:00', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('conference_slots')->insert($public);
        $this->inAgenda($this->member, ...ConferenceSlot::all()->all());
        $draft = $this->talk('Invented draft talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallA, null, ConferenceAbstract::DRAFT);
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallB, null, ConferenceAbstract::HIDDEN);
        $this->inAgenda($this->member, $draft, $hidden);
        $this->assertSame(201, $this->agendaCount());

        $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertSee('My agenda (<span data-agenda-count>199</span>)', false);
        // 199 count, so one more fits.
        $new = $this->talk('Invented new talk', '2027-11-09 15:10:00', '2027-11-09 15:30:00');
        $this->actingAs($this->member)->postJson($this->agendaUrl($new))->assertOk()->assertJson(['state' => 'added', 'count' => 200]);
    }

    public function test_the_button_shows_pressed_state_and_labels_with_the_title(): void
    {
        $on = $this->talk('Invented talk on');
        $off = $this->talk('Invented talk off', '2027-11-09 14:40:00', '2027-11-09 15:00:00');
        $this->inAgenda($this->member, $on);

        $html = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent();

        $this->assertStringContainsString('id="slot-'.$on->id.'"', $html);
        $this->assertStringContainsString('aria-pressed="true" aria-label="Remove from my agenda: Invented talk on"', $html);
        $this->assertStringContainsString('aria-pressed="false" aria-label="Add to my agenda: Invented talk off"', $html);
        $this->assertStringContainsString('action="'.route('conferences.agenda.destroy', [$this->conference->slug, $on->id]).'"', $html);
        $this->assertStringContainsString('action="'.route('conferences.agenda.store', [$this->conference->slug, $off->id]).'"', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('role="status"', $html);
    }

    public function test_items_without_an_abstract_get_a_button_except_in_a_break(): void
    {
        $keynoteSession = new ConferenceSession(['title' => 'Opening keynote (example)', 'kind' => 'keynote']);
        $keynoteSession->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:00:00', 'ends_at' => '2027-11-09 13:50:00'])->save();
        $breakSession = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $breakSession->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $keynote = $this->item('Invented keynote (example)', '2027-11-09 13:00:00', '2027-11-09 13:50:00', $keynoteSession);
        $coffee = $this->item('Invented coffee break (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $breakSession);

        $html = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertSee('Invented coffee break (example)')->getContent();

        $this->assertStringContainsString('aria-label="Add to my agenda: Invented keynote (example)"', $html);
        $this->assertStringNotContainsString('Add to my agenda: Invented coffee break', $html);
        $this->assertStringContainsString('id="slot-'.$coffee->id.'"', $html);

        $this->actingAs($this->member)->post($this->agendaUrl($keynote))->assertRedirect();
        $this->assertSame(1, $this->agendaCount());
        $this->actingAs($this->member)->post($this->agendaUrl($coffee))->assertNotFound();
        $this->assertSame(1, $this->agendaCount());
    }

    public function test_my_agenda_shows_only_agenda_talks_of_the_day_and_keeps_the_day_chips(): void
    {
        $dayTwo = $this->makeSession($this->conference, 'Day two session (example)', '2027-11-10 15:00:00', '2027-11-10 16:00:00');
        $mine = $this->talk('Invented talk in my agenda');
        $this->talk('Invented talk not in it', '2027-11-09 14:40:00', '2027-11-09 15:00:00');
        $mineTwo = $this->talk('Invented day two talk in my agenda', '2027-11-10 15:00:00', '2027-11-10 15:20:00', $this->hallA, $dayTwo);
        $this->inAgenda($this->member, $mine, $mineTwo);

        $html = $this->actingAs($this->member)->get($this->programUrl('?day=2027-11-09&mine=1'))->assertOk()
            ->assertSee('Invented talk in my agenda')
            ->assertDontSee('Invented talk not in it')
            ->assertDontSee('Invented day two talk in my agenda')
            ->getContent();
        // Both day chips stay and keep the mine flag; "My agenda" is the current one with the count.
        $this->assertStringContainsString('?day=2027-11-10&amp;mine=1', $html);
        $this->assertStringContainsString('?day=2027-11-09&amp;mine=1', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*\?day=2027-11-09"\s+aria-current="true"\s*><span>My agenda \(<span data-agenda-count>2<\/span>\)/', $html);
        $this->assertStringContainsString('class="x-chip-sep"', $html);
        // The buttons of the agenda view carry the flag.
        $this->assertStringContainsString('name="mine" value="1"', $html);

        $this->actingAs($this->member)->get($this->programUrl('?day=2027-11-10&mine=1'))->assertOk()->assertSee('Invented day two talk in my agenda')->assertDontSee('Invented talk in my agenda');
        // Without the flag everything shows and the chip links to the agenda view.
        $normal = $this->actingAs($this->member)->get($this->programUrl('?day=2027-11-09'))->assertOk()->assertSee('Invented talk not in it')->getContent();
        $this->assertMatchesRegularExpression('/\?day=2027-11-09&amp;mine=1"\s*><span>My agenda/', $normal);
    }

    public function test_my_agenda_empty_day_text(): void
    {
        $this->talk('Invented talk');
        $this->actingAs($this->member)->get($this->programUrl('?mine=1'))->assertOk()
            ->assertSee('Nothing from this day is in your agenda yet. Use the plus next to a talk.')
            ->assertDontSee('No sessions on this day.');
    }

    public function test_the_agenda_line_shows_only_with_talks_in_the_agenda(): void
    {
        $slot = $this->talk('Invented talk');
        $line = 'Your agenda holds the talks you plan to attend. It is separate from your saved library.';

        $empty = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-agenda-line\s+hidden\s*>\s*<span class="x-muted">'.preg_quote($line, '/').'/', $empty);
        $this->inAgenda($this->member, $slot);
        $html = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-agenda-line\s*>\s*<span class="x-muted">'.preg_quote($line, '/').'/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-agenda-line\s+hidden/', $html);
    }

    public function test_clash_notice_for_overlapping_talks_in_two_rooms(): void
    {
        $one = $this->talk('Invented talk one', '2027-11-09 14:10:00', '2027-11-09 14:40:00', $this->hallA);
        $two = $this->talk('Invented talk two', '2027-11-09 14:30:00', '2027-11-09 15:00:00', $this->hallB);
        $this->inAgenda($this->member, $one, $two);

        foreach (['', '?mine=1'] as $query) {
            $html = $this->actingAs($this->member)->get($this->programUrl($query))->assertOk()->assertSee('Two talks in your agenda overlap')->getContent();
            $this->assertStringContainsString('Invented talk one (<time datetime="2027-11-09T14:10:00Z">09:10</time>, Hall A (example)) and Invented talk two (<time datetime="2027-11-09T14:30:00Z">09:30</time>, Hall B (example)).', $html);
            $this->assertSame(1, substr_count($html, 'Two talks in your agenda overlap'));
            $this->assertStringContainsString('data-agenda-clashes aria-live="polite"', $html);
        }
        // The same room overlaps too, and an item without a room is named without one.
        $three = $this->item('Invented keynote (example)', '2027-11-09 14:35:00', '2027-11-09 14:45:00');
        $this->inAgenda($this->member, $three);
        $html = $this->actingAs($this->member)->get($this->programUrl())->getContent();
        $this->assertSame(3, substr_count($html, 'Two talks in your agenda overlap'));
        $this->assertStringContainsString('Invented keynote (example) (<time datetime="2027-11-09T14:35:00Z">09:35</time>)', $html);
    }

    public function test_no_clash_for_touching_talks(): void
    {
        $one = $this->talk('Invented talk one', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallA);
        $two = $this->talk('Invented talk two', '2027-11-09 14:30:00', '2027-11-09 14:50:00', $this->hallA);
        $this->inAgenda($this->member, $one, $two);

        $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertDontSee('Two talks in your agenda overlap');
    }

    public function test_no_clash_across_days_and_only_with_talks_of_the_member(): void
    {
        $dayTwo = $this->makeSession($this->conference, 'Day two session (example)', '2027-11-10 14:00:00', '2027-11-10 17:00:00');
        $one = $this->talk('Invented talk one', '2027-11-09 14:10:00', '2027-11-09 14:40:00', $this->hallA);
        $nextDay = $this->talk('Invented next day talk', '2027-11-10 14:10:00', '2027-11-10 14:40:00', $this->hallB, $dayTwo);
        $this->talk('Invented talk not mine', '2027-11-09 14:20:00', '2027-11-09 14:50:00', $this->hallB);
        $this->inAgenda($this->member, $one, $nextDay);

        $this->actingAs($this->member)->get($this->programUrl('?day=2027-11-09'))->assertOk()->assertDontSee('Two talks in your agenda overlap');
        $this->actingAs($this->member)->get($this->programUrl('?day=2027-11-10'))->assertOk()->assertDontSee('Two talks in your agenda overlap');
    }

    public function test_clash_notices_stop_at_ten_with_the_count_line(): void
    {
        $slots = [];
        for ($i = 1; $i <= 12; $i++) {
            $slots[] = $this->item('Invented item '.$i, '2027-11-09 14:00:00', '2027-11-09 15:00:00');
        }
        $this->inAgenda($this->member, ...$slots);

        $html = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent();
        $this->assertSame(10, substr_count($html, 'Two talks in your agenda overlap'));
        $this->assertStringContainsString('56 more pairs of talks in your agenda overlap on this day.', $html);

        $json = $this->actingAs($this->member)->postJson($this->agendaUrl($slots[0]))->json();
        $this->assertCount(10, $json['clashes']);
        $this->assertSame(56, $json['more']);
    }

    public function test_clash_times_are_in_the_conference_zone_with_utc_datetime(): void
    {
        // 14:10 UTC is 09:10 in New York in November (after the clocks went back on 7 November).
        $one = $this->talk('Invented talk one', '2027-11-09 14:10:00', '2027-11-09 14:40:00', $this->hallA);
        $two = $this->talk('Invented talk two', '2027-11-09 14:20:00', '2027-11-09 14:50:00', $this->hallB);
        $this->inAgenda($this->member, $one, $two);

        $this->actingAs($this->member)->get($this->programUrl())->assertSee('<time datetime="2027-11-09T14:10:00Z">09:10</time>, Hall A', false)
            ->assertDontSee('>14:10</time>, Hall A', false);
    }

    public function test_titles_are_escaped_in_buttons_and_clash_notices(): void
    {
        $one = $this->talk('<script>alert(1)</script> "one"', '2027-11-09 14:10:00', '2027-11-09 14:40:00', $this->hallA);
        $two = $this->talk('Two <b>bold</b> & more', '2027-11-09 14:20:00', '2027-11-09 14:50:00', $this->hallB);
        $this->inAgenda($this->member, $one, $two);

        $html = $this->actingAs($this->member)->get($this->programUrl())->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('Remove from my agenda: &lt;script&gt;alert(1)&lt;/script&gt; &quot;one&quot;', $html);
        $this->assertStringContainsString('data-title="Two &lt;b&gt;bold&lt;/b&gt; &amp; more"', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &quot;one&quot; (<time', $html);
    }

    public function test_mine_is_ignored_for_a_guest_and_for_odd_values(): void
    {
        $in = $this->talk('Invented talk in', '2027-11-09 14:10:00', '2027-11-09 14:30:00');
        $this->talk('Invented talk out', '2027-11-09 14:40:00', '2027-11-09 15:00:00');
        $this->inAgenda($this->member, $in);

        $this->get($this->programUrl('?mine=1'))->assertOk()->assertSee('Invented talk in')->assertSee('Invented talk out')
            ->assertDontSee('data-agenda-form', false)->assertDontSee('ids[]', false);
        // The only form a guest gets is the hidden calendar form (R4-16).
        $this->assertSame(1, substr_count($this->get($this->programUrl('?mine=1'))->getContent(), '<form'));
        // The chip "My agenda" is in the guest shell (R4-15): hidden, filled in by the script from the browser.
        $this->get($this->programUrl('?mine=1'))->assertSee('data-agenda-guest-chip', false);
        foreach (['?mine=true', '?mine=2', '?mine[]=1', '?mine='] as $query) {
            $this->actingAs($this->member)->get($this->programUrl($query))->assertOk()->assertSee('Invented talk out');
        }
    }

    public function test_an_account_without_the_member_area_sees_the_plain_program(): void
    {
        $this->talk('Invented talk');
        $this->actingAs($this->noRole())->get($this->programUrl('?mine=1'))->assertOk()->assertSee('Invented talk')->assertDontSee('My agenda')->assertDontSee('data-agenda-form', false);
    }

    public function test_a_closed_agenda_shows_no_buttons(): void
    {
        $this->talk('Invented talk');
        // 90 days after 11 November 2027 is 9 February 2028: the day after, the agenda is closed.
        $this->travelTo('2028-02-10 12:00:00');
        $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertSee('Invented talk')->assertDontSee('My agenda')->assertDontSee('data-agenda-form', false);
        $this->travelTo('2028-02-09 12:00:00');
        $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertSee('My agenda');
    }

    public function test_overview_tile_counts_the_featured_conference_and_links_to_mine(): void
    {
        $one = $this->talk('Invented talk one');
        $two = $this->talk('Invented talk two', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $this->inAgenda($this->member, $one, $two);

        $html = $this->actingAs($this->member)->get('/members')->assertOk()->assertSee('Talks in my agenda')->getContent();
        $this->assertMatchesRegularExpression('#<a class="x-card x-thing" href="[^"]*/conferences/exconfag/program\?mine=1"><svg[^>]*>.*?</svg>\s*<b>2</b><span>Talks in my agenda</span></a>#s', $html);
    }

    public function test_overview_tile_falls_back_to_the_newest_past_program_within_90_days(): void
    {
        $this->conference->forceFill(['status' => Conference::PAST])->save();
        $older = $this->makeAgendaConference('exconfold', Conference::PAST, '2027-09-01', '2027-09-03');
        $olderSession = $this->makeSession($older, 'Older session (example)', '2027-09-01 14:00:00', '2027-09-01 15:00:00');
        $olderSlot = $this->talk('Invented older talk', '2027-09-01 14:00:00', '2027-09-01 14:20:00', $this->makeRoom($older), $olderSession, ConferenceAbstract::PUBLISHED, $older);
        $slot = $this->talk('Invented newer talk');
        $this->inAgenda($this->member, $olderSlot, $slot);
        $this->travelTo('2027-11-12 12:00:00');

        // The newest past conference with a published program whose agenda is open.
        $html = $this->actingAs($this->member)->get('/members')->assertOk()->assertSee('Talks in my agenda')->getContent();
        $this->assertStringContainsString('/conferences/exconfag/program?mine=1', $html);
        $this->assertStringNotContainsString('/conferences/exconfold/program', $html);

        // Without a published program the older one is used; once it is past 90 days it is left out.
        $this->conference->forceFill(['program_published_at' => null])->save();
        $html = $this->actingAs($this->member)->get('/members')->assertOk()->getContent();
        $this->assertStringContainsString('/conferences/exconfold/program?mine=1', $html);
        $this->travelTo('2027-12-04 12:00:00');
        $this->actingAs($this->member)->get('/members')->assertOk()->assertDontSee('Talks in my agenda');
    }

    public function test_overview_tile_falls_back_to_an_upcoming_conference_whose_agenda_is_open_but_is_not_featured(): void
    {
        // The featured one (the earliest upcoming) has no published program; a later upcoming one has.
        $this->conference->forceFill(['program_published_at' => null])->save();
        $later = $this->makeAgendaConference('exconflate', Conference::UPCOMING, '2028-03-01', '2028-03-03');
        $this->assertSame($this->conference->id, Conference::featured()->id);

        $this->actingAs($this->member)->get('/members')->assertOk()->assertSee('/conferences/exconflate/program?mine=1', false);
        $this->assertSame($later->id, MemberAgenda::overviewTarget()->id);
        // A draft is never used.
        $later->forceFill(['status' => Conference::DRAFT])->save();
        $this->assertNull(MemberAgenda::overviewTarget());
    }

    public function test_overview_tile_is_left_out_without_an_open_agenda(): void
    {
        $this->conference->forceFill(['program_published_at' => null])->save();
        $this->actingAs($this->member)->get('/members')->assertOk()->assertDontSee('Talks in my agenda');

        $this->conference->forceFill(['program_published_at' => now(), 'status' => Conference::DRAFT])->save();
        $this->actingAs($this->member)->get('/members')->assertOk()->assertDontSee('Talks in my agenda');
        $this->assertNull(MemberAgenda::overviewTarget());
    }

    public function test_download_my_data_lists_the_agenda_without_ids(): void
    {
        $talk = $this->talk('Invented talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00');
        $item = $this->item('Invented keynote (example)', '2027-11-09 13:00:00', '2027-11-09 13:50:00');
        // A talk whose abstract was hidden after the member added it stays in the member's own data.
        $hidden = $this->talk('Invented later hidden talk', '2027-11-10 14:10:00', '2027-11-10 14:30:00', $this->hallB, null, ConferenceAbstract::HIDDEN);
        $this->inAgenda($this->member, $talk, $item, $hidden);

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json('conference_agenda');

        $this->assertSame([
            ['conference' => 'EXCONFAG', 'title' => 'Invented keynote (example)', 'starts_at' => '2027-11-09T13:00:00Z', 'added_at' => '2027-11-01T12:00:00Z'],
            ['conference' => 'EXCONFAG', 'title' => 'Invented talk', 'starts_at' => '2027-11-09T14:10:00Z', 'added_at' => '2027-11-01T12:00:00Z'],
            ['conference' => 'EXCONFAG', 'title' => 'Invented later hidden talk', 'starts_at' => '2027-11-10T14:10:00Z', 'added_at' => '2027-11-01T12:00:00Z'],
        ], $data);
    }

    public function test_download_my_data_holds_only_the_members_own_rows(): void
    {
        $mine = $this->talk('Invented talk mine');
        $theirs = $this->talk('Invented talk theirs', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $other = User::factory()->create();
        $this->inAgenda($this->member, $mine);
        $this->inAgenda($other, $theirs);

        $json = $this->actingAs($this->member)->get('/members/profile/data')->assertOk();
        $this->assertSame(['Invented talk mine'], array_column($json->json('conference_agenda'), 'title'));
        $this->assertStringNotContainsString('Invented talk theirs', $json->getContent());
    }

    public function test_ending_a_membership_deletes_the_rows_and_keeps_others(): void
    {
        $slot = $this->talk('Invented talk');
        $staying = User::factory()->create();
        $this->inAgenda($this->member, $slot);
        $this->inAgenda($staying, $slot);

        app(AnonymizeMember::class)($this->member, now());
        $this->assertSame(0, $this->agendaCount($this->member));
        $this->assertSame(1, $this->agendaCount($staying));
        $this->assertSame('delete', AnonymizeMember::REFERENCES['conference_agenda_items.user_id']);
    }

    public function test_reapplying_an_ending_after_restore_deletes_rows_again(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);
        app(AnonymizeMember::class)($this->member, now());

        // A restore brings the old row back; ending the membership again deletes it again.
        $this->inAgenda($this->member->fresh(), $slot);
        $this->assertSame(1, $this->agendaCount($this->member));
        app(AnonymizeMember::class)($this->member->fresh(), now());
        $this->assertSame(0, $this->agendaCount($this->member));
    }

    public function test_no_log_line_is_written_for_add_or_remove(): void
    {
        $slot = $this->talk('Invented talk');
        $before = [DB::table('content_log')->count(), DB::table('member_admin_log')->count(), DB::table('database_log')->count(), DB::table('teaching_log')->count()];

        $this->actingAs($this->member)->post($this->agendaUrl($slot));
        $this->actingAs($this->member)->delete($this->agendaUrl($slot));

        $this->assertSame($before, [DB::table('content_log')->count(), DB::table('member_admin_log')->count(), DB::table('database_log')->count(), DB::table('teaching_log')->count()]);
    }

    public function test_the_rate_limit_is_60_a_minute_per_member_and_keyed_by_limitkey(): void
    {
        $slot = $this->talk('Invented talk');
        $other = User::factory()->create();

        // Adding and removing share the one limit.
        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($this->member)->postJson($this->agendaUrl($slot))->assertOk();
            $this->actingAs($this->member)->deleteJson($this->agendaUrl($slot))->assertOk();
        }
        $this->actingAs($this->member)->deleteJson($this->agendaUrl($slot))->assertStatus(429);
        $this->actingAs($this->member)->postJson($this->agendaUrl($slot))->assertStatus(429);
        $this->actingAs($other)->postJson($this->agendaUrl($slot))->assertOk();

        $key = md5('conference-agenda'.LimitKey::for('agenda-member', (string) $this->member->id));
        $this->assertTrue(RateLimiter::tooManyAttempts($key, 60));
        $this->assertFalse(RateLimiter::tooManyAttempts(md5('conference-agenda'.'agenda-member|'.$this->member->id), 60));
    }
}
