<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-15: moving the agenda kept in the browser into the account. Invented data only; "today" is pinned by setUpAgenda. */
class ConferenceAgendaMoveTest extends TestCase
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

    private function moveUrl(?Conference $conference = null): string
    {
        return '/conferences/'.($conference ?? $this->conference)->slug.'/agenda/move';
    }

    /** @return list<int> the ids of rows of the member */
    private function rows(?User $member = null): array
    {
        return DB::table('conference_agenda_items')->where('user_id', ($member ?? $this->member)->id)->orderBy('conference_slot_id')->pluck('conference_slot_id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_move_adds_public_slots_of_this_conference(): void
    {
        $a = $this->talk('Invented talk A');
        $b = $this->item('Invented keynote (example)', '2027-11-09 14:40:00', '2027-11-09 15:00:00');

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id, $b->id]])->assertRedirect();

        $this->assertSame([$a->id, $b->id], $this->rows());
    }

    public function test_move_says_talk_for_one_and_talks_for_many(): void
    {
        $a = $this->talk('Invented talk A');
        $b = $this->talk('Invented talk B', '2027-11-09 14:40:00', '2027-11-09 15:00:00');

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id]])->assertSessionHas('agenda_move_status', 'Your talk is now in your agenda.');
        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id, $b->id]])->assertSessionHas('agenda_move_status', 'Your 2 talks are now in your agenda.');
    }

    public function test_move_skips_slots_of_another_conference(): void
    {
        $other = $this->makeAgendaConference('exother');
        $room = $this->makeRoom($other, 'Hall X (example)', 1);
        $session = $this->makeSession($other, 'Other session', '2027-11-09 14:00:00', '2027-11-09 17:00:00');
        $foreign = $this->talk('Invented foreign talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $room, $session, ConferenceAbstract::PUBLISHED, $other);
        $own = $this->talk('Invented own talk');

        $response = $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$foreign->id, $own->id]]);

        $this->assertSame([$own->id], $this->rows());
        $response->assertSessionHas('agenda_move_status', 'Your talk is now in your agenda. 1 was no longer in the program and was left out and removed from this browser.');
    }

    public function test_move_skips_hidden_or_draft_abstracts_and_break_slots(): void
    {
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallA, null, ConferenceAbstract::HIDDEN);
        $draft = $this->talk('Invented draft talk', '2027-11-09 14:40:00', '2027-11-09 15:00:00', $this->hallA, null, ConferenceAbstract::DRAFT);
        $break = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $break->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $coffee = $this->item('Invented coffee (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $break);
        $ok = $this->talk('Invented public talk', '2027-11-09 15:10:00', '2027-11-09 15:30:00');

        $response = $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$hidden->id, $draft->id, $coffee->id, $ok->id]]);

        $this->assertSame([$ok->id], $this->rows());
        $response->assertSessionHas('agenda_move_status', 'Your talk is now in your agenda. 3 were no longer in the program and were left out and removed from this browser.');
    }

    public function test_move_skips_unknown_ids_and_says_how_many_were_left_out(): void
    {
        $this->talk('Invented talk A');

        $response = $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [999991, 999992]]);

        $this->assertSame([], $this->rows());
        $response->assertSessionHas('agenda_move_status', 'Nothing was moved. 2 were no longer in the program and were left out and removed from this browser.');
        $response->assertSessionHas('agenda_forget', ['conference' => 'exconfag', 'ids' => [999991, 999992]]);
        $response->assertRedirect(route('conferences.show', [$this->conference, 'program']).'?mine=1');
    }

    public function test_move_ignores_doubles(): void
    {
        $a = $this->talk('Invented talk A');

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id, (string) $a->id, $a->id]])
            ->assertSessionHas('agenda_move_status', 'Your talk is now in your agenda.')
            ->assertSessionHas('agenda_forget', ['conference' => 'exconfag', 'ids' => [$a->id]]);
        $this->assertSame([$a->id], $this->rows());
    }

    public function test_moving_twice_keeps_one_row_each(): void
    {
        $a = $this->talk('Invented talk A');
        $b = $this->talk('Invented talk B', '2027-11-09 14:40:00', '2027-11-09 15:00:00');

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id, $b->id]]);
        $response = $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id, $b->id]]);

        $this->assertSame([$a->id, $b->id], $this->rows());
        $this->assertSame(2, $this->agendaCount());
        $response->assertSessionHas('agenda_move_status', 'Your 2 talks are now in your agenda.');
    }

    public function test_move_keeps_existing_rows_and_another_members_rows(): void
    {
        $a = $this->talk('Invented talk A');
        $b = $this->talk('Invented talk B', '2027-11-09 14:40:00', '2027-11-09 15:00:00');
        $c = $this->talk('Invented talk C', '2027-11-09 15:10:00', '2027-11-09 15:30:00');
        $other = User::factory()->create();
        $this->inAgenda($this->member, $a);
        $this->inAgenda($other, $c);

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$b->id]]);

        $this->assertSame([$a->id, $b->id], $this->rows());
        $this->assertSame([$c->id], $this->rows($other));
    }

    public function test_move_fills_to_200_in_the_order_sent_and_keeps_the_rest_in_the_browser(): void
    {
        $slots = $this->manySlots(5);
        // 198 rows already: the member has room for two.
        $this->fillAgenda(198);
        $order = [$slots[3]->id, $slots[0]->id, $slots[4]->id, $slots[1]->id];

        $response = $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => $order]);

        $this->assertSame(200, $this->agendaCount($this->member));
        $this->assertContains($slots[3]->id, $this->rows());
        $this->assertContains($slots[0]->id, $this->rows());
        $this->assertNotContains($slots[4]->id, $this->rows());
        $this->assertNotContains($slots[1]->id, $this->rows());
        $response->assertSessionHas('agenda_forget', ['conference' => 'exconfag', 'ids' => [$slots[3]->id, $slots[0]->id]]);
        $response->assertSessionHas('agenda_move_status', 'Your 2 talks are now in your agenda. Your agenda for EXCONFAG is full at 200 talks. 2 stay in this browser.');
    }

    public function test_hidden_rows_do_not_count_toward_the_limit(): void
    {
        $slots = $this->manySlots(2);
        $this->fillAgenda(199);
        // A row of a slot that is not public any more is not counted (the member cannot remove it from the page).
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 20:00:00', '2027-11-09 20:20:00', $this->hallA, null, ConferenceAbstract::HIDDEN);
        $this->inAgenda($this->member, $hidden);

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$slots[0]->id, $slots[1]->id]]);

        $this->assertContains($slots[0]->id, $this->rows());
        $this->assertNotContains($slots[1]->id, $this->rows());
    }

    public function test_move_refuses_more_than_200_ids_and_adds_nothing(): void
    {
        $a = $this->talk('Invented talk A');
        $ids = array_merge([$a->id], range(100000, 100199));

        $response = $this->actingAs($this->member)->from('/members')->post($this->moveUrl(), ['ids' => $ids]);

        $response->assertRedirect('/members')->assertSessionHasErrors(['ids' => 'The agenda in this browser holds more than 200 talks. Nothing was moved.']);
        $response->assertSessionMissing('agenda_forget');
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_refuses_non_numeric_negative_huge_or_keyed_ids_and_adds_nothing(): void
    {
        $a = $this->talk('Invented talk A');
        $bad = [
            [(string) $a->id, 'abc'],
            [$a->id, '1.5'],
            [$a->id, -3],
            [$a->id, 0],
            [$a->id, '99999999999999999999999'],
            [$a->id, '1e3'],
            [$a->id, null],
            [$a->id, [1]],
            ['x' => $a->id],
        ];
        foreach ($bad as $ids) {
            $response = $this->actingAs($this->member)->from('/members')->post($this->moveUrl(), ['ids' => $ids]);
            $response->assertSessionHasErrors();
            $response->assertSessionMissing('agenda_forget');
        }
        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => 'text'])->assertSessionHasErrors(['ids' => 'There was nothing to move.']);
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_refuses_an_empty_or_missing_list(): void
    {
        $this->talk('Invented talk A');

        $this->actingAs($this->member)->post($this->moveUrl())->assertSessionHasErrors(['ids' => 'There was nothing to move.']);
        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => []])->assertSessionHasErrors(['ids' => 'There was nothing to move.']);
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_redirects_to_my_agenda_on_the_first_agenda_day_with_the_message(): void
    {
        $late = $this->makeSession($this->conference, 'Day two', '2027-11-10 14:00:00', '2027-11-10 17:00:00');
        $second = $this->talk('Invented talk day two', '2027-11-10 14:10:00', '2027-11-10 14:30:00', $this->hallA, $late);
        $first = $this->talk('Invented talk day one');

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$second->id, $first->id]])
            ->assertRedirect(route('conferences.show', [$this->conference, 'program']).'?day=2027-11-09&mine=1');

        $page = $this->actingAs($this->member)->withSession(['agenda_move_status' => 'Your 2 talks are now in your agenda.'])->get($this->programUrl('?day=2027-11-09&mine=1'));
        $page->assertOk()->assertSee('Your 2 talks are now in your agenda.');
    }

    public function test_the_forget_marker_is_rendered_once_and_escaped(): void
    {
        $a = $this->talk('Invented talk A');
        $forget = ['conference' => 'exconfag', 'ids' => [$a->id]];

        $html = $this->actingAs($this->member)->withSession(['agenda_forget' => $forget])->get($this->programUrl())->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-agenda-forget='));
        $this->assertStringContainsString('data-agenda-forget="'.e(json_encode($forget)).'"', $html);

        $evil = ['conference' => 'exconfag', 'ids' => ['"><script>alert(1)</script>']];
        $html = $this->actingAs($this->member)->withSession(['agenda_forget' => $evil])->get($this->programUrl())->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);

        // A marker of another conference is not rendered.
        $html = $this->actingAs($this->member)->withSession(['agenda_forget' => ['conference' => 'other', 'ids' => [1]]])->get($this->programUrl())->getContent();
        $this->assertStringNotContainsString('data-agenda-forget', $html);
    }

    public function test_move_answers_404_for_unknown_draft_unpublished_or_closed_and_adds_nothing(): void
    {
        $a = $this->talk('Invented talk A');
        $body = ['ids' => [$a->id]];

        $this->actingAs($this->member)->post('/conferences/nothing-here/agenda/move', $body)->assertNotFound();

        $draft = $this->makeAgendaConference('exdraft');
        $draft->forceFill(['status' => Conference::DRAFT])->save();
        $this->actingAs($this->member)->post($this->moveUrl($draft), $body)->assertNotFound();

        $unpublished = $this->makeAgendaConference('exunpub');
        $unpublished->forceFill(['program_published_at' => null])->save();
        $this->actingAs($this->member)->post($this->moveUrl($unpublished), $body)->assertNotFound();

        // An invalid body on a conference that does not exist is still a 404, not a validation answer.
        $this->actingAs($this->member)->post('/conferences/nothing-here/agenda/move', ['ids' => 'x'])->assertNotFound();

        // The conference ended on 11 November 2027: the 90th day after it is open, the 91st is closed.
        $this->travelTo('2028-02-09 12:00:00');
        $this->actingAs($this->member)->post($this->moveUrl(), $body)->assertRedirect();
        $this->assertSame([$a->id], $this->rows());
        DB::table('conference_agenda_items')->delete();
        $this->travelTo('2028-02-10 00:30:00');
        $this->actingAs($this->member)->post($this->moveUrl(), $body)->assertNotFound();
        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => 'x'])->assertNotFound();
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_sends_a_guest_to_sign_in_and_stores_nothing(): void
    {
        $a = $this->talk('Invented talk A');

        $this->post($this->moveUrl(), ['ids' => [$a->id]])->assertRedirect('/members/sign-in');
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_answers_a_json_guest_with_401(): void
    {
        $a = $this->talk('Invented talk A');

        $this->postJson($this->moveUrl(), ['ids' => [$a->id]])->assertUnauthorized();
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_refuses_an_account_without_the_member_area(): void
    {
        $a = $this->talk('Invented talk A');

        foreach ([$this->noRole(), User::factory()->unapproved()->create()] as $user) {
            $this->actingAs($user)->post($this->moveUrl(), ['ids' => [$a->id]])->assertForbidden();
        }
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_move_needs_the_csrf_token(): void
    {
        $a = $this->talk('Invented talk A');
        $this->app->instance('env', 'staging');

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id]])->assertStatus(419);
        $this->assertSame(0, $this->agendaCount());
        $this->actingAs($this->member)->withSession(['_token' => 'token'])->post($this->moveUrl(), ['ids' => [$a->id], '_token' => 'token'])->assertRedirect();
        $this->assertSame(1, $this->agendaCount());
    }

    public function test_move_is_limited_to_ten_an_hour_per_member(): void
    {
        $a = $this->talk('Invented talk A');
        $other = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id]])->assertRedirect();
        }
        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id]])->assertStatus(429);
        $this->actingAs($other)->post($this->moveUrl(), ['ids' => [$a->id]])->assertRedirect();

        $key = md5('conference-agenda-move'.LimitKey::for('agenda-move', (string) $this->member->id));
        $this->assertTrue(RateLimiter::tooManyAttempts($key, 10));
        $this->assertFalse(RateLimiter::tooManyAttempts(md5('conference-agenda-move'.'agenda-move|'.$this->member->id), 10));
        // Its own limit: the move does not use up the 60 a minute of the plus button.
        $this->assertFalse(RateLimiter::tooManyAttempts(md5('conference-agenda'.LimitKey::for('agenda-member', (string) $this->member->id)), 1));
    }

    public function test_move_ignores_a_posted_member_id(): void
    {
        $a = $this->talk('Invented talk A');
        $victim = User::factory()->create();

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id], 'user_id' => $victim->id, 'user' => $victim->id]);

        $this->assertSame([$a->id], $this->rows());
        $this->assertSame([], $this->rows($victim));
    }

    public function test_get_on_the_move_address_answers_405(): void
    {
        $this->talk('Invented talk A');

        $this->actingAs($this->member)->get($this->moveUrl())->assertStatus(405);
        $this->get($this->moveUrl())->assertStatus(405);
    }

    public function test_move_writes_no_log_line(): void
    {
        $a = $this->talk('Invented talk A');
        Log::spy();

        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => [$a->id, 999999]]);
        $this->actingAs($this->member)->post($this->moveUrl(), ['ids' => 'bad']);

        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        Log::shouldNotHaveReceived('log');
    }

    /**
     * Public slots with a published abstract each, on the default session, one minute apart.
     *
     * @return list<ConferenceSlot>
     */
    private function manySlots(int $count): array
    {
        $slots = [];
        for ($i = 0; $i < $count; $i++) {
            $start = now()->setDate(2027, 11, 9)->setTime(14, 0)->addMinutes($i * 5);
            $slots[] = $this->talk('Invented bulk talk '.$i, $start->format('Y-m-d H:i:s'), $start->copy()->addMinutes(4)->format('Y-m-d H:i:s'));
        }

        return $slots;
    }

    /** Puts rows for $count public items into the member's agenda. */
    private function fillAgenda(int $count): void
    {
        $session = $this->makeSession($this->conference, 'Filler session', '2027-11-10 14:00:00', '2027-11-10 20:00:00');
        for ($i = 0; $i < $count; $i++) {
            $slot = $this->item('Invented filler '.$i, '2027-11-10 14:00:00', '2027-11-10 14:05:00', $session);
            $this->inAgenda($this->member, $slot);
        }
    }
}
