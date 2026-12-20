<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\RestoreRoleDifference;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-32: the "Last restore" card on the System page. */
class SystemRestoreCardTest extends TestCase
{
    use RefreshDatabase;

    private function restored(): void
    {
        SystemValue::put(SystemValue::LAST_RESTORE_AT, '2027-02-03T10:15:00+00:00');
        SystemValue::put(SystemValue::LAST_RESTORE_FILE, 'db-2027-02-02-030000.sql.gz');
        SystemValue::put(SystemValue::LAST_RESTORE_REAPPLIED, '2');
    }

    private function difference(User $member, string $before, string $after): void
    {
        (new RestoreRoleDifference)->forceFill(['member_id' => $member->id, 'roles_before' => $before, 'roles_after' => $after, 'created_at' => now()])->save();
    }

    public function test_an_admin_sees_the_last_restore_and_the_members_whose_roles_differ(): void
    {
        $this->restored();
        $member = User::factory()->create(['first_name' => 'Greta', 'last_name' => 'Holm']);
        $this->difference($member, 'admin', '');

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertOk()
            ->assertSee('Last restore')
            ->assertSee('Restored db-2027-02-02-030000.sql.gz on 3 February 2027, 10:15 UTC.')
            ->assertSee('Ended memberships applied again: 2.')
            ->assertSee('Greta Holm')
            ->assertSee('/admin/members/'.$member->id)
            ->assertSee('Before: Admin. Now: none.')
            ->assertSee('Check each change.');
    }

    public function test_a_reviewer_and_a_conference_team_member_are_listed_for_admins(): void
    {
        $this->restored();
        $reviewer = User::factory()->create(['first_name' => 'Rhea', 'last_name' => 'Reviewer']);
        $team = User::factory()->create(['first_name' => 'Tamsin', 'last_name' => 'Teamwell']);
        $this->difference($reviewer, 'reviewer', '');
        $this->difference($team, '', 'conference_team');

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertOk()
            ->assertSee('Rhea Reviewer')
            ->assertSee('Before: Reviewer. Now: none.')
            ->assertSee('Tamsin Teamwell')
            ->assertSee('Now: Conference team.', false);
    }

    public function test_the_card_says_when_no_role_differs(): void
    {
        $this->restored();

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertSee('No admin, final editor, member-management, reviewer or conference team role differs from before the restore.');
    }

    public function test_an_ended_member_in_the_list_shows_as_a_member_who_has_since_left(): void
    {
        $this->restored();
        $member = User::factory()->create(['first_name' => 'Greta', 'last_name' => 'Holm']);
        $this->difference($member, '', 'final_editor');
        $member->forceFill(['first_name' => '', 'last_name' => '', 'membership_ended_at' => now()])->save();

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertSee('A member who has since left')
            ->assertDontSee('/admin/members/'.$member->id.'"', false);
    }

    public function test_the_card_is_not_shown_before_any_restore(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertOk()
            ->assertDontSee('Last restore');
    }

    /** @return array<string, array{Role}> */
    public static function rolesWithoutAdmin(): array
    {
        return [
            'editor' => [Role::Editor], 'reviewer' => [Role::Reviewer], 'final editor' => [Role::FinalEditor],
            'conference team' => [Role::ConferenceTeam], 'Database Lead' => [Role::DatabaseLead], 'lecture team' => [Role::LectureTeam],
        ];
    }

    #[DataProvider('rolesWithoutAdmin')]
    public function test_every_role_without_admin_is_refused_the_system_page(Role $role): void
    {
        $this->restored();
        $this->difference(User::factory()->create(['first_name' => 'Greta']), 'admin', '');

        $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin/system')->assertForbidden()->assertDontSee('Greta');
    }

    public function test_a_member_is_refused_and_a_guest_is_sent_to_sign_in_from_the_system_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/system')->assertForbidden();
        auth()->logout();
        $this->get('/admin/system')->assertRedirect('/members/sign-in');
    }
}
