<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-17: the list, the detail page and the tab bar count. */
class ProposalAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    public function test_the_list_shows_name_level_title_and_step_tag(): void
    {
        $proposal = LectureProposal::factory()->create(['name' => 'Priya Invented', 'level' => 'Master', 'title' => 'An invented title', 'step' => 2]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertOk()
            ->assertSee('Priya Invented · Master')->assertSee('An invented title')->assertSee('Step 3 of 8: Selected')
            ->assertSee('href="'.url('/admin/teaching/proposals/'.$proposal->id).'"', false);
    }

    public function test_an_outcome_replaces_the_step_tag(): void
    {
        LectureProposal::factory()->create(['step' => 2, 'outcome' => 'declined', 'outcome_at' => now()]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertSee('Declined')->assertDontSee('Step 3 of 8');
    }

    public function test_open_proposals_come_first_then_newest(): void
    {
        LectureProposal::factory()->create(['title' => 'Closed newest', 'outcome' => 'declined', 'created_at' => '2026-12-05 10:00:00']);
        LectureProposal::factory()->create(['title' => 'Open oldest', 'created_at' => '2026-11-01 10:00:00']);
        LectureProposal::factory()->create(['title' => 'Open newest', 'created_at' => '2026-12-01 10:00:00']);

        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertSeeInOrder(['Open newest', 'Open oldest', 'Closed newest']);
    }

    public function test_the_empty_list(): void
    {
        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertSee('No proposals yet.');
    }

    public function test_proposals_come_first_in_the_sub_navigation(): void
    {
        LectureProposal::factory()->count(2)->create();

        $this->actingAs($this->team)->get('/admin/teaching/library')
            ->assertSeeInOrder(['Proposals (2)', 'Autumn program', 'Teaching library']);
    }

    public function test_the_tab_bar_counts_proposals_to_answer(): void
    {
        $this->actingAs($this->team)->get('/admin')->assertDontSee('proposals to answer');

        LectureProposal::factory()->create(['step' => 0]);
        LectureProposal::factory()->create(['step' => 1]);
        LectureProposal::factory()->create(['step' => 1, 'outcome' => 'declined']);
        LectureProposal::factory()->create(['step' => 2]);

        $this->actingAs($this->team)->get('/admin')->assertSee('<small>2<span class="x-vh"> proposals to answer</span></small>', false);
    }

    public function test_the_count_is_not_shown_to_roles_without_the_tab(): void
    {
        LectureProposal::factory()->create(['step' => 0]);
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->get('/admin')->assertOk()->assertDontSee('proposals to answer');
    }

    public function test_the_detail_shows_every_field_and_the_address_as_text(): void
    {
        $series = LectureSeries::factory()->create(['year' => 2027]);
        $proposal = LectureProposal::factory()->create([
            'lecture_series_id' => $series->id, 'name' => 'Elif Invented', 'title' => 'An invented title', 'description' => 'First line.'."\n".'Second line.',
            'level' => 'Bachelor', 'format' => 'Other', 'outcomes' => 'Invented outcomes.', 'email' => 'elif@example.test', 'expertise' => 'Invented expertise.',
            'availability' => 'September or November', 'timezone_note' => 'Eastern Time', 'materials_offer' => 'Invented materials.', 'support_wish' => 'Invented support.',
            'created_at' => '2026-12-05 10:00:00', 'token_hash' => str_repeat('ab', 32), 'slides_path' => 'teaching/secret-slides.pdf',
        ]);

        $page = $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->assertOk();
        $page->assertSee('Proposal by Elif Invented, not a member · Bachelor · available: September or November')
            ->assertSee('An invented title')->assertSee('First line.')->assertSee('Format and length')->assertSee('Invented outcomes.')
            ->assertSee('E-mail address')->assertSee('elif@example.test')->assertDontSee('mailto:', false)
            ->assertSee('Your expertise on the topic')->assertSee('Eastern Time')->assertSee('Invented materials.')->assertSee('Invented support.')
            ->assertSee('Sent on 5 December 2026')->assertSee('Autumn series 2027')->assertSee('Back to the proposals');
        // The token hash and the slides path never appear.
        $page->assertDontSee(str_repeat('ab', 32))->assertDontSee('secret-slides');
    }

    public function test_a_proposal_without_a_call_and_a_member_proposal(): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id, 'availability' => null]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertSee('No call')->assertDontSee('not a member')->assertDontSee('available:');
    }

    public function test_the_step_list_marks_the_current_step_with_aria_current(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 3]);

        $html = $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->getContent();
        $this->assertSame(1, substr_count($html, 'aria-current="step"'));
        $this->assertMatchesRegularExpression('/<li class="x-now" aria-current="step"><span>4<\/span>Scheduled<\/li>/', $html);
        $this->assertSame(3, substr_count($html, 'class="x-done"'));
    }

    public function test_the_to_do_items_come_as_a_plain_list_without_checkboxes(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 4]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertSee('To do at this step')->assertSee('Slides received')->assertSee('Permissions for recording and slides signed')
            ->assertDontSee('type="checkbox"', false);
    }

    public function test_outcomes_offered_per_step(): void
    {
        $expected = [
            0 => ['Needs changes', 'Declined', 'Deferred to next autumn', 'Withdrawn'],
            1 => ['Needs changes', 'Declined', 'Deferred to next autumn', 'Withdrawn'],
            2 => ['Deferred to next autumn', 'Withdrawn'],
            3 => ['Deferred to next autumn', 'Withdrawn', 'Canceled'],
            7 => ['Deferred to next autumn', 'Withdrawn', 'Canceled'],
        ];
        foreach ($expected as $step => $labels) {
            $proposal = LectureProposal::factory()->create(['step' => $step]);
            $html = $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->getContent();
            preg_match_all('/<button class="x-chip" type="submit" name="outcome" value="[a-z_]+">([^<]+)<\/button>/', $html, $found);
            $this->assertSame($labels, $found[1], 'step '.$step);
            $this->assertStringContainsString('Write the feedback first. The speaker sees the outcome and the feedback together.', $html);
        }
    }

    public function test_the_first_and_last_step_have_the_right_buttons(): void
    {
        $first = LectureProposal::factory()->create(['step' => 0]);
        $last = LectureProposal::factory()->create(['step' => 7]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$first->id)->assertSee('Move to: Under review')->assertDontSee('One step back');
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$last->id)->assertSee('Published in the Teaching library')->assertSee('One step back')->assertDontSee('Move to:');
    }

    public function test_with_an_outcome_only_the_notice_and_reopen_show(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 2, 'outcome' => 'deferred', 'outcome_at' => now()]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertSee('Outcome: Deferred to next autumn')->assertSee('What the speaker reads:')->assertSee('Reopen the proposal')
            ->assertDontSee('To do at this step')->assertDontSee('Or another outcome')->assertDontSee('aria-label="Progress"', false)
            ->assertSee('ERN owner')->assertSee('Internal notes');
    }

    public function test_texts_are_escaped(): void
    {
        $proposal = LectureProposal::factory()->create([
            'name' => '<b>Name</b>', 'title' => '<script>alert(1)</script>', 'level' => 'Master', 'description' => '<script>alert(2)</script>',
            'availability' => '<i>soon</i>', 'internal_notes' => '<script>alert(3)</script>',
        ]);

        $this->actingAs($this->team)->get('/admin/teaching/proposals')->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b>Name</b>', false);
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertDontSee('<script>', false)->assertDontSee('<b>Name</b>', false)->assertDontSee('<i>soon</i>', false)
            ->assertSee('&lt;script&gt;alert(2)&lt;/script&gt;', false)->assertSee('&lt;script&gt;alert(3)&lt;/script&gt;', false);
    }

    public function test_the_new_views_have_no_unescaped_output(): void
    {
        foreach (['proposals', 'proposal', 'proposal-delete', '_stamp'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/admin/teaching/'.$view.'.blade.php')), $view);
        }
    }
}
