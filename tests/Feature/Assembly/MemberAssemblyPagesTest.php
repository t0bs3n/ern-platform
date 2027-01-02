<?php

namespace Tests\Feature\Assembly;

use App\Models\Assembly;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R8-09: the list and the page of a General Assembly for members. Invented members only. */
class MemberAssemblyPagesTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private function page(Assembly $assembly, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? User::factory()->ordinary()->create())->get('/members/assemblies/'.$assembly->id);
    }

    public function test_the_list_shows_upcoming_first_then_past_and_never_drafts_or_canceled(): void
    {
        $this->assembly(Assembly::INVITED, '2027-09-01 18:00', 'Europe/Berlin', ['title' => 'Later invited one']);
        $this->assembly(Assembly::OPEN, '2027-03-01 18:00', 'Europe/Berlin', ['title' => 'Earlier open one']);
        $this->assembly(Assembly::ENDED, '2025-05-01 18:00', 'Europe/Berlin', ['title' => 'Old ended one']);
        $this->assembly(Assembly::ENDED, '2026-05-01 18:00', 'Europe/Berlin', ['title' => 'Newer ended one']);
        $this->assembly(Assembly::DRAFT, '2027-05-01 18:00', 'Europe/Berlin', ['title' => 'Secret draft']);
        $this->assembly(Assembly::CANCELED, '2027-06-01 18:00', 'Europe/Berlin', ['title' => 'Called off one']);

        $this->actingAs(User::factory()->create())->get('/members/assemblies')->assertOk()
            ->assertSeeInOrder(['General Assemblies', 'Upcoming', 'Earlier open one', 'In session', 'Later invited one', 'Past', 'Newer ended one', 'Old ended one'])
            ->assertDontSee('Secret draft')
            ->assertDontSee('Called off one');
    }

    public function test_the_list_says_so_when_there_is_no_assembly(): void
    {
        $this->assembly(Assembly::DRAFT);

        $this->actingAs(User::factory()->create())->get('/members/assemblies')->assertOk()
            ->assertSee('No General Assembly has been called yet.')
            ->assertDontSee('Upcoming')
            ->assertDontSee('Past');
    }

    public function test_an_invited_assembly_whose_date_has_passed_stays_under_upcoming(): void
    {
        $this->assembly(Assembly::INVITED, '2020-01-10 18:00', 'Europe/Berlin', ['title' => 'Overdue one']);

        $this->actingAs(User::factory()->create())->get('/members/assemblies')->assertSeeInOrder(['Upcoming', 'Overdue one'])->assertDontSee('Past');
    }

    public function test_the_page_shows_date_time_with_zone_format_and_the_numbered_agenda(): void
    {
        $assembly = $this->assembly(Assembly::INVITED, '2027-03-12 18:00', 'Europe/Berlin', ['agenda' => "Welcome\nReports"]);

        $this->page($assembly)->assertOk()
            ->assertSee('Invented General Assembly')
            ->assertSee('12 March 2027')
            ->assertSee('18:00 (Berlin time)')
            ->assertSee('In person')
            ->assertSee('<ol style="overflow-wrap:anywhere">', false)
            ->assertSeeInOrder(['Agenda', '<li>Welcome</li>', '<li>Reports</li>'], false);
    }

    public function test_times_are_shown_in_the_assemblys_own_zone(): void
    {
        $berlin = $this->assembly(Assembly::INVITED, '2027-03-12 23:30', 'Europe/Berlin');
        $newYork = $this->assembly(Assembly::INVITED, '2027-07-04 19:00', 'America/New_York');

        $this->page($berlin)->assertSee('12 March 2027')->assertSee('23:30 (Berlin time)');
        $this->page($newYork)->assertSee('4 July 2027')->assertSee('19:00 (New York time)');
    }

    public function test_place_and_video_link_follow_the_format(): void
    {
        $inPerson = $this->assembly(Assembly::INVITED, attributes: ['format' => Assembly::IN_PERSON, 'place' => 'Hall One', 'video_link' => 'https://video.example/in-person']);
        $hybrid = $this->assembly(Assembly::INVITED, attributes: ['format' => Assembly::HYBRID, 'place' => 'Hall Two', 'video_link' => 'https://video.example/hybrid']);
        $online = $this->assembly(Assembly::INVITED, attributes: ['format' => Assembly::ONLINE, 'place' => 'Hall Three', 'video_link' => 'https://video.example/online']);

        $this->page($inPerson)->assertSee('Place')->assertSee('Hall One')->assertDontSee('Video link')->assertDontSee('video.example');
        $this->page($hybrid)->assertSee('Hall Two')->assertSee('Video link')
            ->assertSee('<a class="x-link" href="https://video.example/hybrid" rel="noopener noreferrer">https://video.example/hybrid</a>', false);
        $this->page($online)->assertDontSee('Place')->assertDontSee('Hall Three')->assertSee('https://video.example/online');
    }

    public function test_a_video_link_that_is_not_https_is_not_printed(): void
    {
        $assembly = $this->assembly(Assembly::INVITED, attributes: ['format' => Assembly::ONLINE, 'video_link' => 'javascript:alert(1)']);

        $this->page($assembly)->assertOk()->assertDontSee('javascript:')->assertDontSee('Video link');
    }

    public function test_an_ordinary_member_reads_you_may_vote(): void
    {
        $this->page($this->assembly(), User::factory()->ordinary()->create())
            ->assertSee('Your membership: Ordinary member, you may vote.');
    }

    public function test_an_extraordinary_member_reads_attend_and_speak(): void
    {
        $this->page($this->assembly(), User::factory()->extraordinary()->create())
            ->assertSee('Extraordinary member: you may attend and speak. Only ordinary members vote (statutes § 15).')
            ->assertDontSee('you may vote.');
    }

    public function test_a_member_without_a_kind_reads_write_to_the_board(): void
    {
        $this->page($this->assembly(), User::factory()->create())
            ->assertSee('Your kind of membership is not set yet. Write to board@esportsresearch.net before the assembly.')
            ->assertDontSee('you may vote.');
    }

    public function test_an_honorary_member_gets_the_line_of_their_kind(): void
    {
        $this->page($this->assembly(), User::factory()->ordinary()->honorary()->create())->assertSee('Ordinary member, you may vote.');
        $this->page($this->assembly(), User::factory()->extraordinary()->honorary()->create())->assertSee('you may attend and speak.');
        $this->page($this->assembly(), User::factory()->honorary()->create())->assertSee('not set yet');
    }

    public function test_a_member_who_asked_to_end_the_membership_reads_they_do_not_vote(): void
    {
        $member = User::factory()->ordinary()->create(['membership_end_requested_at' => '2026-11-03 10:00:00']);

        $this->page($this->assembly(), $member)->assertOk()
            ->assertSee('You left ERN on 3 November 2026. You do not vote at the assembly.')
            ->assertDontSee('you may vote.');
    }

    public function test_the_leaving_date_is_read_in_the_assembly_time_zone_not_in_utc(): void
    {
        // 23:30 UTC on 3 November is already 4 November in Berlin (winter time, UTC+1) and in Tokyo.
        $member = User::factory()->ordinary()->create(['membership_end_requested_at' => '2026-11-03 23:30:00']);

        $this->page($this->assembly(), $member)->assertSee('You left ERN on 4 November 2026.');
        $this->page($this->assembly(Assembly::INVITED, '2027-03-12 18:00', 'America/New_York'), $member)->assertSee('You left ERN on 3 November 2026.');
    }

    public function test_a_member_who_asked_to_end_the_membership_still_sees_the_page_and_the_list(): void
    {
        $member = User::factory()->extraordinary()->create(['membership_end_requested_at' => now()]);
        $assembly = $this->assembly();

        $this->actingAs($member)->get('/members/assemblies')->assertOk()->assertSee('Invented General Assembly');
        $this->page($assembly, $member)->assertOk()->assertSee('You do not vote at the assembly.')->assertDontSee('attend and speak');
    }

    public function test_an_ended_assembly_shows_no_kind_line_and_no_reload(): void
    {
        $this->page($this->assembly(Assembly::ENDED, '2025-03-12 18:00'))->assertOk()
            ->assertDontSee('Your membership')
            ->assertDontSee('Reload')
            ->assertDontSee('data-assembly-state', false);
    }

    public function test_an_open_assembly_has_the_reload_link_and_the_state_marker(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);

        $this->page($assembly)->assertOk()
            ->assertSee('In session')
            ->assertSee('>Reload</a>', false)
            ->assertSee('href="'.url('/members/assemblies/'.$assembly->id).'"', false)
            ->assertSee('data-assembly-state="'.url('/members/assemblies/'.$assembly->id.'/state').'"', false)
            ->assertSeeText('Something changed. Reload the page.')
            ->assertSee('class="x-card x-stays" role="status" hidden data-assembly-notice', false)
            ->assertSee('role="status" hidden', false);
    }

    public function test_an_invited_assembly_has_neither_reload_nor_marker(): void
    {
        $this->page($this->assembly(Assembly::INVITED))->assertOk()
            ->assertSee('Upcoming')
            ->assertDontSee('Reload')
            ->assertDontSee('data-assembly-state', false)
            ->assertDontSee('Something changed');
    }

    public function test_a_draft_and_a_canceled_assembly_answer_404_on_page_and_state(): void
    {
        $member = User::factory()->ordinary()->create();
        foreach ([Assembly::DRAFT, Assembly::CANCELED] as $status) {
            $assembly = $this->assembly($status);
            $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertNotFound();
            $this->actingAs($member)->get('/members/assemblies/'.$assembly->id.'/state')->assertNotFound();
        }
    }

    public function test_an_unknown_id_answers_404_and_a_word_does_not_reach_the_page(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/members/assemblies/99999')->assertNotFound();
        $this->actingAs($member)->get('/members/assemblies/99999999999999999999999')->assertNotFound();
        $this->actingAs($member)->get('/members/assemblies/abc')->assertNotFound();
        $this->actingAs($member)->get('/members/assemblies/abc/state')->assertNotFound();
    }

    public function test_raw_html_in_title_place_and_agenda_is_shown_as_text(): void
    {
        $assembly = $this->assembly(Assembly::INVITED, attributes: [
            'title' => 'Hall <script>alert(1)</script>', 'format' => Assembly::HYBRID, 'place' => '<b>Bold place</b>', 'agenda' => "<img src=x onerror=alert(2)>\nNormal point",
        ]);

        $this->page($assembly)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<b>Bold place</b>', false)
            ->assertDontSee('<img src=x', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('&lt;b&gt;Bold place&lt;/b&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(2)&gt;', false);
        $this->actingAs(User::factory()->create())->get('/members/assemblies')->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_the_page_shows_no_other_members_name_or_address(): void
    {
        $other = User::factory()->ordinary()->create(['first_name' => 'Zora', 'last_name' => 'Otherperson', 'email' => 'zora.other@example.test']);
        $assembly = $this->assembly(Assembly::OPEN);

        $this->page($assembly)->assertOk()->assertDontSee('Zora')->assertDontSee('Otherperson')->assertDontSee('zora.other@example.test');
        $this->actingAs(User::factory()->create())->get('/members/assemblies')->assertDontSee('Zora');
        $this->assertNotNull($other->id);
    }

    public function test_the_invitation_link_is_the_page_address(): void
    {
        $assembly = $this->assembly();

        $this->assertSame(route('members.assemblies.show', $assembly->id, false), parse_url($assembly->memberPageUrl(), PHP_URL_PATH));
    }
}
