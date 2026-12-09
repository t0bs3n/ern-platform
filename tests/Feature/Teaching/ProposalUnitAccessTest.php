<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-24: access to "Create the teaching unit" and "Accept the changes". A wrong role changes nothing. */
class ProposalUnitAccessTest extends TestCase
{
    use MakesProposalUnits;
    use RefreshDatabase;

    private LectureProposal $proposal;

    private TeachingUnit $linked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProposalUnits();
        $this->proposal = $this->proposalAtMaterials(['title' => 'An invented lecture without a unit']);
        $other = $this->withMaterials($this->proposalAtMaterials(['title' => 'An invented lecture with a unit']));
        $this->linked = $this->unitFor($other);
        // The setup above wrote lines and files as the lecture team: the tests count what comes after.
        $this->linkedLines = TeachingLog::count();
    }

    private int $linkedLines = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['create' => ['create'], 'accept' => ['accept']];
    }

    private function send(?User $user, string $which, mixed $override = null): TestResponse
    {
        // The setup signed in as the lecture team; a guest is nobody.
        $user === null ? auth()->logout() : null;
        $client = $user ? $this->actingAs($user) : $this;
        if ($which === 'create') {
            return $client->post('/admin/teaching/proposals/'.($override ?? $this->proposal->id).'/unit');
        }

        return $client->post('/admin/teaching/units/'.($override ?? $this->linked->id).'/accept', ['sent_at' => (string) Carbon::parse('2026-12-08 11:30:00', 'UTC')->getTimestamp()]);
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame(1, TeachingUnit::count(), 'no unit was made');
        $this->assertSame($this->linkedLines, TeachingLog::count());
        $this->assertNull(LectureProposal::query()->whereKey($this->linked->lecture_proposal_id)->value('materials_accepted_at'));
        $this->assertArrayNotHasKey('from_speaker', $this->linked->fresh()->draft ?? []);
        $this->assertSame(1, count($this->filesIn('teaching')), 'only the proposal file of the setup, none in a unit folder');
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $which): void
    {
        $this->send(null, $which)->assertRedirect('/members/sign-in');
        $this->assertNothingWritten();
    }

    #[DataProvider('addresses')]
    public function test_members_editors_database_leads_reviewers_the_conference_team_and_final_editors_get_403(string $which): void
    {
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $which)->assertForbidden();
        }
        $this->assertNothingWritten();
    }

    public function test_the_lecture_team_and_admins_pass(): void
    {
        $this->send(User::factory()->withRoles(Role::LectureTeam)->create(), 'create')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, TeachingUnit::count());

        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->send($admin, 'accept')->assertRedirect('/admin/teaching/units/'.$this->linked->id.'#from-speaker')->assertSessionHasNoErrors();
        $this->assertNotNull($this->linked->fresh()->draft['from_speaker']);
    }

    public function test_an_admin_can_create_too(): void
    {
        $this->send(User::factory()->withRoles(Role::Admin)->create(), 'create')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, TeachingUnit::count());
    }

    #[DataProvider('addresses')]
    public function test_a_non_numeric_or_unknown_id_answers_404(string $which): void
    {
        foreach (['abc', '0x1', '999999', '1.5'] as $id) {
            $this->send($this->team, $which, $id)->assertNotFound();
        }
        $this->assertNothingWritten();
    }

    #[DataProvider('addresses')]
    public function test_a_get_on_an_action_address_is_not_allowed(string $which): void
    {
        $address = $which === 'create' ? '/admin/teaching/proposals/'.$this->proposal->id.'/unit' : '/admin/teaching/units/'.$this->linked->id.'/accept';
        $this->actingAs($this->team)->get($address)->assertStatus(405);
    }

    #[DataProvider('addresses')]
    public function test_without_the_csrf_token_both_answer_419_and_change_nothing(string $which): void
    {
        Mail::fake();
        // The test run switches the check off; switch it back on, as the existing 419 tests do.
        $this->app->instance('env', 'staging');

        $this->send($this->team, $which)->assertStatus(419);

        $this->assertNothingWritten();
        $this->assertSame(1, DB::table('teaching_units')->count());
    }
}
