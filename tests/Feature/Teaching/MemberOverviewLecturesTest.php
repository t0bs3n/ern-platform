<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R3-15: the row "My lectures" in the member overview. */
class MemberOverviewLecturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_row_shows_the_newest_proposal_and_its_status(): void
    {
        $member = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => $member->id, 'title' => 'The older invented lecture', 'created_at' => now()->subDays(2)]);
        LectureProposal::factory()->create(['user_id' => $member->id, 'title' => 'The newest invented lecture', 'step' => 1, 'created_at' => now()->subDay()]);

        $html = $this->actingAs($member)->get('/members')->assertOk()->getContent();

        $this->assertStringContainsString('<h2 class="x-h2">For you</h2>', $html);
        $this->assertStringContainsString('<span class="x-item-meta">My lectures</span><span class="x-item-title">The newest invented lecture</span><span class="x-item-by">Under review</span>', $html);
        $this->assertStringContainsString('href="'.route('teaching.my-lectures').'"', $html);
        $this->assertStringNotContainsString('The older invented lecture', $html);
    }

    public function test_the_row_shows_an_outcome_instead_of_the_step(): void
    {
        $member = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => $member->id, 'outcome' => 'needs_changes', 'outcome_at' => now()]);

        $this->actingAs($member)->get('/members')->assertOk()->assertSee('<span class="x-item-by">Needs changes</span>', false);
    }

    public function test_no_row_without_a_proposal(): void
    {
        $html = $this->actingAs(User::factory()->create())->get('/members')->assertOk()->getContent();

        $this->assertStringNotContainsString('My lectures', $html);
        $this->assertStringNotContainsString('For you', $html);
    }

    public function test_no_row_for_another_members_or_a_guest_proposal(): void
    {
        $member = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => User::factory()->create()->id, 'title' => 'Not mine']);
        LectureProposal::factory()->create(['user_id' => null, 'email' => $member->email, 'title' => 'A guest one']);

        $html = $this->actingAs($member)->get('/members')->assertOk()->getContent();

        $this->assertStringNotContainsString('Not mine', $html);
        $this->assertStringNotContainsString('A guest one', $html);
        $this->assertStringNotContainsString('My lectures', $html);
    }

    public function test_the_proposal_title_is_escaped_in_the_row(): void
    {
        $member = User::factory()->create();
        LectureProposal::factory()->create(['user_id' => $member->id, 'title' => '<i>x</i>']);

        $html = $this->actingAs($member)->get('/members')->assertOk()->getContent();

        $this->assertStringContainsString('&lt;i&gt;x&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<i>x</i>', $html);
    }
}
