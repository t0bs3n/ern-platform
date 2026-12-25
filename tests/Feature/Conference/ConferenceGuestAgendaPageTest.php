<?php

namespace Tests\Feature\Conference;

use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-15: the page markup for guests (the agenda itself lives in the browser) and the move form for members. Invented data only. */
class ConferenceGuestAgendaPageTest extends TestCase
{
    use MakesAgenda;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAgenda();
    }

    public function test_a_guest_gets_sign_in_links_and_hidden_buttons_for_public_slots(): void
    {
        $slot = $this->talk('Invented talk A');
        $item = $this->item('Invented keynote (example)', '2027-11-09 15:10:00', '2027-11-09 15:30:00');

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-agenda-guest-link'));
        $this->assertStringContainsString('href="'.route('login').'" class="x-save x-agbtn" data-agenda-guest-link aria-label="Sign in to add to my agenda: Invented talk A"', $html);
        $this->assertSame(2, substr_count($html, '<button type="button" hidden class="x-save x-agbtn" data-agenda-guest '));
        $this->assertStringContainsString('data-slot="'.$slot->id.'"', $html);
        $this->assertStringContainsString('data-slot="'.$item->id.'"', $html);
        $this->assertStringContainsString('data-start="2027-11-09T14:10:00Z" data-end="2027-11-09T14:30:00Z" data-time="09:10" data-room="Hall A (example)" aria-pressed="false" aria-label="Add to my agenda: Invented talk A"', $html);
    }

    public function test_the_only_guest_form_is_the_hidden_calendar_form_without_ids(): void
    {
        $this->talk('Invented talk A');

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        // R4-16: one form, for the calendar file, with no id in the markup. Nothing else posts the agenda of a guest.
        $this->assertSame(1, substr_count($html, 'data-agenda-ics '));
        $this->assertStringContainsString('<form method="POST" action="'.route('conferences.agenda.ics.guest', 'exconfag').'" data-agenda-ics data-conference="exconfag"', $html);
        $this->assertSame(1, preg_match_all('/<form\b[^>]*data-agenda-ics/', $html));
        $this->assertSame(1, preg_match_all('/<form\b[^>]*action="[^"]*agenda/', $html));
        $this->assertMatchesRegularExpression('/<div class="x-row x-between x-small x-noprint" hidden data-agenda-guest-line>.*Add my agenda to my calendar/s', $html);
        $this->assertStringNotContainsString('agenda/', $html);
        $this->assertStringNotContainsString('ids[]', $html);
        $this->assertStringNotContainsString('data-agenda-form', $html);
        $this->assertStringNotContainsString('data-agenda-ics-id', $html);
        $this->assertStringContainsString('The file does not change when the program changes. Download it again after a change.', $html);
    }

    public function test_breaks_get_no_guest_button(): void
    {
        $break = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $break->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $this->item('Invented coffee (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $break);

        $html = $this->get($this->programUrl())->assertOk()->assertSee('Invented coffee (example)')->getContent();

        $this->assertStringNotContainsString('data-agenda-guest ', $html);
        $this->assertStringNotContainsString('data-agenda-guest-link', $html);
    }

    public function test_the_guest_shell_is_hidden_and_carries_the_wording(): void
    {
        $this->talk('Invented talk A');

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        $this->assertStringContainsString('<div hidden data-agenda-guest-root data-conference="exconfag"', $html);
        $this->assertStringContainsString('data-text-added="Added to your agenda. It is kept in this browser. Sign in to keep it in your account."', $html);
        $this->assertStringContainsString('data-text-removed="Removed from your agenda."', $html);
        $this->assertStringContainsString('data-text-full="Your agenda for EXCONFAG is full at 200 talks. Remove one to add another."', $html);
        $this->assertStringContainsString('data-text-blocked="This browser does not let the site keep your agenda. Sign in to add talks."', $html);
        $this->assertStringContainsString('hidden data-agenda-guest-line>', $html);
        $this->assertStringContainsString('<span class="x-muted">Your agenda holds the talks you plan to attend. It is separate from your saved library. It is kept in this browser. <a class="x-link" href="'.route('login').'">Sign in</a> to keep it in your account.', $html);
        $this->assertStringContainsString('data-text-calendar-empty="There is nothing in your agenda to add to your calendar."', $html);
        $this->assertStringContainsString('hidden data-agenda-guest-chip', $html);
        $this->assertStringContainsString('My agenda (<span data-agenda-guest-count>0</span>)', $html);
        $this->assertStringContainsString('<div class="x-empty" hidden data-agenda-guest-empty>Nothing from this day is in your agenda yet. Use the plus next to a talk.</div>', $html);
        $this->assertStringContainsString('role="status" style="margin:0" data-agenda-status>', $html);
        $this->assertStringContainsString('data-agenda-clashes aria-live="polite"', $html);
    }

    public function test_data_slots_lists_only_public_slots_of_this_conference(): void
    {
        $public = $this->talk('Invented talk A');
        $item = $this->item('Invented keynote (example)', '2027-11-09 15:10:00', '2027-11-09 15:30:00');
        $hidden = $this->talk('Invented hidden talk', '2027-11-09 15:40:00', '2027-11-09 16:00:00', $this->hallA, null, ConferenceAbstract::HIDDEN);
        $other = $this->makeAgendaConference('exother');
        $otherSession = $this->makeSession($other, 'Other session', '2027-11-09 14:00:00', '2027-11-09 17:00:00');
        $foreign = $this->talk('Invented foreign talk', '2027-11-09 14:10:00', '2027-11-09 14:30:00', $this->makeRoom($other, 'Hall X (example)', 1), $otherSession, ConferenceAbstract::PUBLISHED, $other);
        $break = new ConferenceSession(['title' => 'Coffee (example)', 'kind' => 'break']);
        $break->forceFill(['conference_id' => $this->conference->id, 'starts_at' => '2027-11-09 13:50:00', 'ends_at' => '2027-11-09 14:00:00'])->save();
        $coffee = $this->item('Invented coffee (example)', '2027-11-09 13:50:00', '2027-11-09 14:00:00', $break);

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        $this->assertStringContainsString('data-slots="'.$public->id.' '.$item->id.'"', $html);
        foreach ([$hidden, $foreign, $coffee] as $slot) {
            $this->assertDoesNotMatchRegularExpression('/data-slots="[^"]*\b'.$slot->id.'\b/', $html);
        }
    }

    public function test_guest_data_is_escaped(): void
    {
        $this->talk('Invented <b>"quoted"</b> talk');

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        $this->assertStringNotContainsString('<b>"quoted"</b>', $html);
        $this->assertStringContainsString('data-title="Invented &lt;b&gt;&quot;quoted&quot;&lt;/b&gt; talk"', $html);
    }

    public function test_guest_mine_keeps_the_flag_in_day_chips(): void
    {
        $this->talk('Invented talk A');

        $html = $this->get($this->programUrl('?mine=1'))->assertOk()->getContent();

        $this->assertStringContainsString('?day=2027-11-09&amp;mine=1"', $html);
        $this->assertStringContainsString('data-mine="1"', $html);
        $this->assertStringContainsString('aria-current="true" ><span>My agenda', $html);
        $this->assertStringContainsString('data-mine="0"', $this->get($this->programUrl())->getContent());
    }

    public function test_no_guest_shell_when_the_agenda_is_closed_or_the_program_unpublished(): void
    {
        $this->talk('Invented talk A');
        $this->travelTo('2028-02-10 12:00:00');
        $closed = $this->get($this->programUrl())->assertOk()->assertSee('Invented talk A')->getContent();
        $this->assertStringNotContainsString('data-agenda-guest', $closed);

        $this->travelTo('2027-11-01 12:00:00');
        $this->conference->forceFill(['program_published_at' => null])->save();
        $unpublished = $this->get($this->programUrl())->assertOk()->getContent();
        $this->assertStringNotContainsString('data-agenda-guest', $unpublished);
    }

    public function test_members_and_accounts_without_the_member_area_get_no_guest_controls(): void
    {
        $this->talk('Invented talk A');

        foreach ([User::factory()->create(), $this->noRole()] as $user) {
            $html = $this->actingAs($user)->get($this->programUrl())->assertOk()->getContent();
            $this->assertStringNotContainsString('data-agenda-guest', $html);
        }
        $this->assertStringNotContainsString('data-agenda-move', $this->actingAs($this->noRole())->get($this->programUrl())->getContent());
    }

    public function test_the_move_form_is_offered_hidden_to_members_on_the_program_and_the_overview(): void
    {
        $this->talk('Invented talk A');
        $member = User::factory()->create();

        $program = $this->actingAs($member)->get($this->programUrl())->assertOk()->getContent();
        $this->assertStringContainsString('<form method="POST" action="'.route('conferences.agenda.move', 'exconfag').'" class="x-card x-notice" data-agenda-move data-conference="exconfag" hidden', $program);
        $this->assertStringContainsString('data-label="Move the :n talks saved in this browser into your account" data-label-one="Move the 1 talk saved in this browser into your account"', $program);
        $this->assertStringContainsString('name="_token"', $program);
        $this->assertStringContainsString('<strong>Saved in this browser</strong>', $program);

        $overview = $this->actingAs($member)->get('/members')->assertOk()->getContent();
        $this->assertStringContainsString('action="'.route('conferences.agenda.move', 'exconfag').'"', $overview);
        $this->assertSame(1, substr_count($overview, 'data-agenda-move '));
    }

    public function test_no_move_form_for_guests_or_when_the_agenda_is_closed(): void
    {
        $this->talk('Invented talk A');
        $member = User::factory()->create();

        $this->assertStringNotContainsString('data-agenda-move', $this->get($this->programUrl())->getContent());

        $this->travelTo('2028-02-10 12:00:00');
        $this->assertStringNotContainsString('data-agenda-move', $this->actingAs($member)->get($this->programUrl())->getContent());
        $this->assertStringNotContainsString('agenda/move', $this->actingAs($member)->get('/members')->getContent());
    }

    public function test_the_guest_program_sets_only_the_session_cookie(): void
    {
        $this->talk('Invented talk A');

        $names = array_map(fn ($c) => $c->getName(), $this->get($this->programUrl())->headers->getCookies());

        $this->assertSame([config('session.cookie')], $names);
    }

    public function test_the_guest_agenda_script_keeps_its_promises(): void
    {
        $script = file_get_contents(public_path('js/ern.js'));
        $start = strpos($script, '// Guest agenda (R4-15)');
        $end = strpos($script, '// End of the guest agenda block.');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertGreaterThan($start, $end);
        $block = substr($script, $start, $end - $start);

        // It sits outside the General Assembly block (R8-09) and the personal agenda block (R4-14).
        foreach ([['// General Assembly page (R8-09)', '// End of the General Assembly page block.'], ['// Personal agenda (R4-14)', '// End of the personal agenda block.']] as [$open, $close]) {
            $this->assertTrue(strpos($script, $close) < $start || strpos($script, $open) > $end, $open);
        }

        $this->assertStringContainsString("'ern.agenda.v1'", $block);
        $this->assertStringContainsString('LIMIT = 200', $block);
        $this->assertStringContainsString('Number.isSafeInteger', $block);
        // R4-16: the calendar form is filled and checked by the script, never sent by it (the visitor's press sends it).
        $this->assertStringContainsString('form[data-agenda-ics]', $block);
        $this->assertStringContainsString("addEventListener('submit'", $block);
        $this->assertStringContainsString('preventDefault()', $block);
        foreach (['fetch(', 'XMLHttpRequest', 'sendBeacon', 'innerHTML', 'insertAdjacentHTML', 'eval(', 'document.cookie', 'sessionStorage', '.submit(', 'requestSubmit', '.click(', 'WebSocket', 'EventSource'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $block, $forbidden);
        }
        // The key is named once, nowhere else in the script or the views.
        $this->assertSame(1, substr_count($script, 'ern.agenda.v1'));
        $this->assertSame(1, substr_count($script, 'ern.saved.v1'));
    }
}
