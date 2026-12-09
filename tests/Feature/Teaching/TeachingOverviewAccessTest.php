<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TeachingOverviewAccessTest extends TestCase
{
    use MakesTeachingOverview;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixTime();
        $this->everyLine();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sees_nothing_of_teaching(Role $role): void
    {
        $response = $this->overview(User::factory()->withRoles($role)->create())->assertOk()
            ->assertDontSee('Proposals to answer')
            ->assertDontSee('Owner: Lecture team');
        foreach (self::LINE_PIECES as $piece) {
            $response->assertDontSee($piece);
        }
    }

    public function test_the_data_makes_every_line_for_the_lecture_team(): void
    {
        $response = $this->overview($this->team)->assertOk();
        foreach (self::LINE_PIECES as $piece) {
            $response->assertSee($piece);
        }
    }

    public function test_a_database_lead_sees_no_teaching_line_or_tile(): void
    {
        $this->sees_nothing_of_teaching(Role::DatabaseLead);
    }

    public function test_an_editor_sees_no_teaching_line_or_tile(): void
    {
        $this->sees_nothing_of_teaching(Role::Editor);
    }

    public function test_a_reviewer_sees_no_teaching_line_or_tile(): void
    {
        $this->sees_nothing_of_teaching(Role::Reviewer);
    }

    public function test_a_conference_team_member_sees_no_teaching_line_or_tile(): void
    {
        $this->sees_nothing_of_teaching(Role::ConferenceTeam);
    }

    public function test_a_final_editor_sees_no_teaching_line_or_tile(): void
    {
        $this->sees_nothing_of_teaching(Role::FinalEditor);
    }

    public function test_a_plain_member_is_refused_the_overview(): void
    {
        $this->overview(User::factory()->create())->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/admin')->assertRedirect('/members/sign-in');
    }
}
