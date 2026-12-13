<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-14: who may add to and remove from an agenda, and which slots answer 404. Invented data only. */
class ConferenceAgendaAccessTest extends TestCase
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

    public function test_a_guest_posting_is_sent_to_sign_in(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);

        $this->post($this->agendaUrl($slot))->assertRedirect('/members/sign-in');
        $this->delete($this->agendaUrl($slot))->assertRedirect('/members/sign-in');
        $this->assertSame(1, $this->agendaCount());
        $this->post($this->agendaUrl($slot), ['user_id' => $this->member->id])->assertRedirect('/members/sign-in');
    }

    public function test_a_guest_json_request_gets_401(): void
    {
        $slot = $this->talk('Invented talk');

        $this->postJson($this->agendaUrl($slot))->assertUnauthorized();
        $this->deleteJson($this->agendaUrl($slot))->assertUnauthorized();
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_an_account_without_member_area_gets_403(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);

        foreach ([$this->noRole(), User::factory()->unapproved()->create()] as $user) {
            $this->actingAs($user)->post($this->agendaUrl($slot))->assertForbidden();
            $this->actingAs($user)->delete($this->agendaUrl($slot))->assertForbidden();
            $this->actingAs($user)->postJson($this->agendaUrl($slot))->assertForbidden();
        }
        $this->assertSame(1, $this->agendaCount());
    }

    public function test_a_slot_of_another_conference_answers_404(): void
    {
        $other = $this->makeAgendaConference('exconfag2', Conference::UPCOMING, '2027-12-01', '2027-12-03');
        $otherSession = $this->makeSession($other, 'Other session (example)', '2027-12-01 15:00:00', '2027-12-01 16:00:00');
        $otherSlot = $this->talk('Invented other talk', '2027-12-01 15:00:00', '2027-12-01 15:20:00', $this->makeRoom($other), $otherSession, ConferenceAbstract::PUBLISHED, $other);
        $mine = $this->talk('Invented talk');

        // The other conference's slot through this conference's address, and the other way round.
        $this->actingAs($this->member)->post($this->agendaUrl($otherSlot))->assertNotFound();
        $this->actingAs($this->member)->delete($this->agendaUrl($otherSlot))->assertNotFound();
        $this->actingAs($this->member)->post('/conferences/exconfag2/agenda/'.$mine->id)->assertNotFound();
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_a_slot_of_an_unpublished_program_answers_404(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);
        $this->conference->forceFill(['program_published_at' => null])->save();

        $this->actingAs($this->member)->post($this->agendaUrl($slot))->assertNotFound();
        $this->actingAs($this->member)->delete($this->agendaUrl($slot))->assertNotFound();
        $this->assertSame(1, $this->agendaCount());
    }

    public function test_a_slot_of_a_draft_conference_answers_404(): void
    {
        $slot = $this->talk('Invented talk');
        $this->conference->forceFill(['status' => Conference::DRAFT])->save();

        $this->actingAs($this->member)->post($this->agendaUrl($slot))->assertNotFound();
        $this->actingAs($this->member)->delete($this->agendaUrl($slot))->assertNotFound();
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_a_draft_or_hidden_abstract_slot_answers_404(): void
    {
        $draft = $this->talk('Invented draft talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->hallA, null, ConferenceAbstract::DRAFT);
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 14:40:00', '2027-11-09 15:00:00', $this->hallA, null, ConferenceAbstract::HIDDEN);

        foreach ([$draft, $hidden] as $slot) {
            $this->actingAs($this->member)->post($this->agendaUrl($slot))->assertNotFound();
            $this->actingAs($this->member)->delete($this->agendaUrl($slot))->assertNotFound();
        }
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_an_item_in_a_break_answers_404_and_other_items_are_accepted(): void
    {
        $break = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $break->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $coffee = $this->item('Invented coffee (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $break);
        $assembly = $this->item('Invented assembly (example)');

        $this->actingAs($this->member)->post($this->agendaUrl($coffee))->assertNotFound();
        $this->actingAs($this->member)->delete($this->agendaUrl($coffee))->assertNotFound();
        $this->actingAs($this->member)->post($this->agendaUrl($assembly))->assertRedirect();
        $this->assertSame(1, $this->agendaCount());
    }

    public function test_an_unknown_slot_or_conference_answers_404_and_non_numeric_is_not_routed(): void
    {
        $slot = $this->talk('Invented talk');

        $this->actingAs($this->member)->post('/conferences/exconfag/agenda/999999')->assertNotFound();
        $this->actingAs($this->member)->delete('/conferences/exconfag/agenda/999999')->assertNotFound();
        $this->actingAs($this->member)->post('/conferences/nothing-here/agenda/'.$slot->id)->assertNotFound();
        $this->actingAs($this->member)->delete('/conferences/nothing-here/agenda/'.$slot->id)->assertNotFound();
        // `agenda/move` is the address of the move (R4-15), not a slot: it is tested in ConferenceAgendaMoveTest.
        $this->actingAs($this->member)->post('/conferences/exconfag/agenda/abc')->assertStatus(404);
        $this->actingAs($this->member)->post('/conferences/EXCONFAG/agenda/'.$slot->id)->assertStatus(404);
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_a_closed_agenda_answers_404(): void
    {
        $slot = $this->talk('Invented talk');
        // The conference ended on 11 November 2027; 90 days later is 9 February 2028.
        $this->travelTo('2028-02-09 12:00:00');
        $this->actingAs($this->member)->post($this->agendaUrl($slot))->assertRedirect();
        $this->travelTo('2028-02-10 00:30:00');
        $this->actingAs($this->member)->post($this->agendaUrl($slot))->assertNotFound();
        $this->actingAs($this->member)->delete($this->agendaUrl($slot))->assertNotFound();
        $this->assertSame(1, $this->agendaCount());
    }

    public function test_one_members_agenda_is_never_visible_to_another(): void
    {
        $a = $this->talk('Invented talk A', '2027-11-09 14:10:00', '2027-11-09 14:40:00', $this->hallA);
        $b = $this->talk('Invented talk B', '2027-11-09 14:20:00', '2027-11-09 14:50:00', $this->hallB);
        $other = User::factory()->create();
        $this->inAgenda($this->member, $a, $b);

        $html = $this->actingAs($other)->get($this->programUrl())->assertOk()->assertDontSee('Two talks in your agenda overlap')->getContent();
        $this->assertStringNotContainsString('aria-pressed="true"', $html);
        $this->assertStringContainsString('My agenda (<span data-agenda-count>0</span>)', $html);
        $this->actingAs($other)->get($this->programUrl('?mine=1'))->assertOk()->assertDontSee('Invented talk A')->assertSee('Nothing from this day is in your agenda yet.');
        $this->actingAs($other)->get('/members')->assertOk()->assertSee('<b>0</b><span>Talks in my agenda</span>', false);
        // The answer of the other member counts only the other member's rows.
        $this->actingAs($other)->postJson($this->agendaUrl($a))->assertOk()->assertJson(['count' => 1, 'clashes' => []]);
        $this->assertSame(2, $this->agendaCount($this->member));
    }

    public function test_a_member_cannot_remove_another_members_row(): void
    {
        $slot = $this->talk('Invented talk');
        $other = User::factory()->create();
        $this->inAgenda($this->member, $slot);

        $this->actingAs($other)->delete($this->agendaUrl($slot))->assertRedirect();
        $this->actingAs($other)->deleteJson($this->agendaUrl($slot))->assertOk()->assertJson(['count' => 0]);
        $this->assertSame(1, $this->agendaCount($this->member));
    }

    public function test_a_posted_user_id_is_ignored(): void
    {
        $slot = $this->talk('Invented talk');
        $other = User::factory()->create();

        $this->actingAs($this->member)->post($this->agendaUrl($slot), ['user_id' => $other->id, 'conference_slot_id' => 99999])->assertRedirect();
        $this->assertSame(1, $this->agendaCount($this->member));
        $this->assertSame(0, $this->agendaCount($other));
        $this->actingAs($this->member)->call('DELETE', $this->agendaUrl($slot), ['user_id' => $other->id]);
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_get_on_the_agenda_address_is_not_a_page(): void
    {
        $slot = $this->talk('Invented talk');

        $this->actingAs($this->member)->get($this->agendaUrl($slot))->assertStatus(405);
        $this->get($this->agendaUrl($slot))->assertStatus(405);
    }

    public function test_the_program_page_for_a_member_is_no_store(): void
    {
        $this->talk('Invented talk');

        $cache = (string) $this->actingAs($this->member)->get($this->programUrl())->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertSame(0, DB::table('conference_agenda_items')->count());
    }
}
