<?php

namespace Tests\Feature\Admin;

use App\Assembly\BoardUpdate;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\ContentLog;
use App\Models\MemberAdminLog;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-20: access to "Update the board list" (GET and POST). Only an admin with a fresh password passes; a wrong role changes nothing. */
class AssemblyBoardAccessTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $assembly;

    private AssemblyVote $vote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::ENDED);
        $this->vote = $this->vote($this->assembly, AssemblyVote::CONFIRMED, [
            'kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 2, 'present_count' => 4, 'ballots_count' => 4, 'empty_count' => 0,
        ]);
        foreach ([['Anna', 'Alder', 1], ['Ben', 'Birke', 2]] as $i => [$first, $last, $rank]) {
            $member = $this->named($first, $last);
            $this->candidate($this->vote, $member, $member->full_name, $i + 1)
                ->forceFill(['votes' => 3, 'rank' => $rank, 'outcome' => AssemblyCandidate::ELECTED, 'accepted_at' => now()])->save();
        }
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return ['GET' => ['get'], 'POST' => ['post']];
    }

    private function address(string $id = ''): string
    {
        return '/admin/assembly/'.($id === '' ? $this->assembly->id : $id).'/board';
    }

    /** The preview address (GET) or a refused application with a forged fingerprint (POST); a real fingerprint is taken from the page. */
    private function send(?User $user, string $method, bool $fresh, ?string $address = null): TestResponse
    {
        $client = $user === null ? $this : $this->actingAs($user);
        if ($fresh && $user !== null) {
            $client = $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user);
        }
        $use = [$this->vote->id => 'whole'];
        if ($method === 'get') {
            return $client->get(($address ?? $this->address()).'?'.http_build_query(['use' => $use]));
        }

        return $client->post($address ?? $this->address(), ['use' => $use, 'fingerprint' => $this->fingerprint()]);
    }

    private function fingerprint(): string
    {
        $plan = app(BoardUpdate::class)->plan($this->assembly, [$this->vote->id => 'whole']);
        $this->assertIsNotString($plan);

        return $plan->fingerprint();
    }

    private function snapshot(): string
    {
        return json_encode([
            AssemblyVote::orderBy('id')->get()->toArray(), TeamMember::orderBy('id')->get()->toArray(),
            ContentLog::count(), MemberAdminLog::count(),
        ]);
    }

    #[DataProvider('methods')]
    public function test_admin_with_fresh_password_passes(string $method): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $response = $this->send($admin, $method, true);
        $method === 'get' ? $response->assertOk() : $response->assertRedirect('/admin/assembly/'.$this->assembly->id);
    }

    #[DataProvider('methods')]
    public function test_member_editor_lecture_team_database_lead_conference_team_get_403_and_nothing_changes(string $method): void
    {
        $fingerprint = $this->fingerprint();
        $before = $this->snapshot();

        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, true)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertNotSame('', $fingerprint);
    }

    #[DataProvider('methods')]
    public function test_wrong_role_never_sees_password_page(string $method): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->send($editor, $method, false)->assertForbidden();
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($editor);
        $this->send($editor, $method, false)->assertForbidden();
    }

    #[DataProvider('methods')]
    public function test_guest_redirected_to_sign_in(string $method): void
    {
        $fingerprint = $this->fingerprint();
        $before = $this->snapshot();

        $this->send(null, $method, false)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
        $this->assertNotSame('', $fingerprint);
    }

    #[DataProvider('methods')]
    public function test_stale_password_redirects_to_password_check(string $method): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $fingerprint = $this->fingerprint();
        $before = $this->snapshot();

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($admin);
        $this->send($admin, $method, false)->assertRedirect('/members/confirm-password');
        $this->assertSame($before, $this->snapshot());
        $this->assertNotSame('', $fingerprint);
    }

    #[DataProvider('methods')]
    public function test_no_password_confirmation_at_all_redirects_to_password_check(string $method): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $before = $this->snapshot();

        $this->send($admin, $method, false)->assertRedirect('/members/confirm-password');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('methods')]
    public function test_unknown_assembly_404(string $method): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->send($admin, $method, true, $this->address('999999'))->assertNotFound();
    }

    #[DataProvider('methods')]
    public function test_non_numeric_id_404(string $method): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->send($admin, $method, true, '/admin/assembly/abc/board')->assertNotFound();
    }

    #[DataProvider('methods')]
    public function test_unapproved_admin_403(string $method): void
    {
        $before = $this->snapshot();

        $this->send(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, true)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('methods')]
    public function test_wrong_roles_cannot_update_board_from_unopposed(string $method): void
    {
        $solo = $this->vote($this->assembly, AssemblyVote::CONFIRMED, ['topic' => 'election', 'places' => 1, 'position' => 5, 'present_count' => 4, 'ballots_count' => 4, 'yes_count' => 4, 'no_count' => 0, 'abstain_count' => 0, 'passed' => true]);
        $member = $this->named('Una', 'Solo');
        $this->candidate($solo, $member, $member->full_name)->forceFill(['votes' => 4, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED, 'accepted_at' => now()])->save();
        $before = $this->snapshot();

        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $client = $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs(User::factory()->withRoles(...$roles)->create());
            $response = $method === 'get'
                ? $client->get($this->address().'?'.http_build_query(['use' => [$solo->id => 'chair1']]))
                : $client->post($this->address(), ['use' => [$solo->id => 'chair1'], 'fingerprint' => str_repeat('a', 64)]);
            $response->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertNull($solo->fresh()->applied_at);
    }
}
