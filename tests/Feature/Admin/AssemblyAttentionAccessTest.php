<?php

namespace Tests\Feature\Admin;

use App\Admin\Attention;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-21: who sees the assembly lines. The data of every line is present, as in TeachingOverviewAccessTest. */
class AssemblyAttentionAccessTest extends TestCase
{
    use MakesAssemblyOverview;
    use RefreshDatabase;

    /** One piece of text of each line. */
    private const PIECES = [
        'have no kind of membership set',
        'Invite to Draft Assembly by',
        'invited in writing to Invited Assembly',
        'An e-mail to all members has paused',
        'The invitation to Paused Assembly has paused',
        'Some invitations to Late Assembly went out fewer than',
        'Sending the invitation to Stopped Assembly was stopped half way',
        'Missed Assembly was planned for',
        'A vote result of Voting Assembly waits for confirmation',
        'The signed minutes of Minutes Assembly are not uploaded yet',
        'The board list waits for the election result of Board Assembly',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixTime();
        $this->everyLine();
    }

    protected function tearDown(): void
    {
        $this->resetTime();
        parent::tearDown();
    }

    private function everyLine(): void
    {
        $this->ahead(20, Assembly::DRAFT, 'Draft Assembly');
        $invited = $this->ahead(40, Assembly::INVITED, 'Invited Assembly');
        $this->failure($this->invitation($invited), MemberMailingFailure::BY_POST);
        $this->general(MemberMailing::PAUSED, 60);
        $paused = $this->ahead(45, Assembly::INVITED, 'Paused Assembly');
        $this->invitation($paused, MemberMailing::PAUSED, ['paused_at' => now()->subHour(), 'finished_at' => null]);
        $late = $this->ahead(10, Assembly::INVITED, 'Late Assembly');
        $this->invitation($late);
        $stopped = $this->ahead(50, Assembly::INVITED, 'Stopped Assembly');
        $this->invitation($stopped, MemberMailing::CANCELED, ['finished_at' => now()]);
        $this->ahead(-2, Assembly::INVITED, 'Missed Assembly');
        $voting = $this->ahead(0, Assembly::OPEN, 'Voting Assembly');
        $this->vote($voting, AssemblyVote::CLOSED);
        $this->ahead(-60, Assembly::ENDED, 'Minutes Assembly', ['ended_at' => now()->subDays(40)]);
        $this->endedWithBoard(5, 'Board Assembly');
        User::factory()->create();
    }

    private function sees_none_of_them(Role $role): void
    {
        $response = $this->overview(User::factory()->withRoles($role)->create())->assertOk()->assertDontSee('Owner: Admin');
        foreach (self::PIECES as $piece) {
            $response->assertDontSee($piece);
        }
    }

    public function test_an_admin_sees_every_assembly_line(): void
    {
        $response = $this->overview($this->admin())->assertOk();
        foreach (self::PIECES as $piece) {
            $response->assertSee($piece);
        }
    }

    public function test_an_editor_sees_none_of_them(): void
    {
        $this->sees_none_of_them(Role::Editor);
    }

    public function test_a_lecture_team_member_sees_none_of_them(): void
    {
        $this->sees_none_of_them(Role::LectureTeam);
    }

    public function test_a_database_lead_sees_none_of_them(): void
    {
        $this->sees_none_of_them(Role::DatabaseLead);
    }

    public function test_a_reviewer_a_conference_team_member_and_a_final_editor_see_none_of_them(): void
    {
        $this->sees_none_of_them(Role::Reviewer);
        $this->sees_none_of_them(Role::ConferenceTeam);
        $this->sees_none_of_them(Role::FinalEditor);
    }

    public function test_a_plain_member_gets_403_and_the_class_gives_them_no_line(): void
    {
        $member = User::factory()->create();
        $this->overview($member)->assertForbidden();

        $this->actingAs($member);
        $text = json_encode(app(Attention::class)->forCurrentUser());
        foreach (self::PIECES as $piece) {
            $this->assertStringNotContainsString($piece, $text);
        }
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/admin')->assertRedirect('/members/sign-in');
    }
}
