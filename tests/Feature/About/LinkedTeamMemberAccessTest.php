<?php

namespace Tests\Feature\About;

use App\Enums\Role;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-18: who may link and unlink About Us entries. Editors and admins only. */
class LinkedTeamMemberAccessTest extends TestCase
{
    use RefreshDatabase;

    private TeamMember $entry;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = TeamMember::create(['group' => 'board', 'name' => 'Typed Name', 'role_title' => 'Treasurer']);
        $this->target = User::factory()->create(['first_name' => 'Rafael', 'last_name' => 'Monteiro']);
    }

    private function link(): string
    {
        return '/admin/content/people/'.$this->entry->id.'/account';
    }

    /** @return array<string, array{0: Role}> */
    public static function editingRoles(): array
    {
        return ['editor' => [Role::Editor], 'admin' => [Role::Admin]];
    }

    /** @return array<string, array{0: Role|null}> */
    public static function wrongRoles(): array
    {
        return ['member' => [null], 'database lead' => [Role::DatabaseLead], 'lecture team' => [Role::LectureTeam], 'conference team' => [Role::ConferenceTeam]];
    }

    #[DataProvider('editingRoles')]
    public function test_editor_and_admin_link_and_unlink(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();

        $this->actingAs($user)->put($this->link(), ['user_id' => $this->target->id])->assertRedirect();
        $this->assertSame($this->target->id, $this->entry->fresh()->user_id);

        $this->actingAs($user)->delete($this->link())->assertRedirect();
        $this->assertNull($this->entry->fresh()->user_id);
    }

    #[DataProvider('wrongRoles')]
    public function test_wrong_roles_get_403(?Role $role): void
    {
        $user = $role === null ? User::factory()->create() : User::factory()->withRoles($role)->create();

        $this->actingAs($user)->put($this->link(), ['user_id' => $this->target->id])->assertForbidden();
        $this->actingAs($user)->get('/admin/content/people/'.$this->entry->id)->assertForbidden();
        $this->assertNull($this->entry->fresh()->user_id);

        $this->entry->forceFill(['user_id' => $this->target->id])->save();
        $this->actingAs($user)->delete($this->link())->assertForbidden();
        $this->assertSame($this->target->id, $this->entry->fresh()->user_id);
    }

    public function test_guest_is_sent_to_sign_in(): void
    {
        $this->put($this->link(), ['user_id' => $this->target->id])->assertRedirect(route('login'));
        $this->delete($this->link())->assertRedirect(route('login'));
        $this->get('/admin/content/people/'.$this->entry->id)->assertRedirect(route('login'));
        $this->assertNull($this->entry->fresh()->user_id);
    }

    public function test_non_numeric_person_is_404(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->put('/admin/content/people/abc/account', ['user_id' => $this->target->id])->assertNotFound();
        $this->actingAs($editor)->delete('/admin/content/people/abc/account')->assertNotFound();
        $this->actingAs($editor)->get('/admin/content/people/abc')->assertNotFound();
    }

    /** @return array<string, string> */
    private function termBody(): array
    {
        return ['group' => 'board', 'name' => 'Typed Name', 'role_title' => 'Treasurer', 'term_from' => '2024-01-01', 'term_until' => '2026-01-31'];
    }

    #[DataProvider('editingRoles')]
    public function test_editor_and_admin_save_terms(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();

        $this->actingAs($user)->put('/admin/content/people/'.$this->entry->id, $this->termBody())->assertRedirect();
        $this->assertSame('2026-01-31', $this->entry->fresh()->term_until->toDateString());
        $this->actingAs($user)->post('/admin/content/people', ['name' => 'Other Person'] + $this->termBody())->assertRedirect();
        $this->assertSame('2024-01-01', TeamMember::where('name', 'Other Person')->firstOrFail()->term_from->toDateString());
    }

    #[DataProvider('wrongRoles')]
    public function test_wrong_roles_cannot_save_terms(?Role $role): void
    {
        $user = $role === null ? User::factory()->create() : User::factory()->withRoles($role)->create();

        $this->actingAs($user)->put('/admin/content/people/'.$this->entry->id, $this->termBody())->assertForbidden();
        $this->actingAs($user)->post('/admin/content/people', ['name' => 'Other Person'] + $this->termBody())->assertForbidden();
        $this->actingAs($user)->get('/admin/content/people/'.$this->entry->id)->assertForbidden();
        $this->assertNull($this->entry->fresh()->term_until);
        $this->assertDatabaseMissing('team_members', ['name' => 'Other Person']);
    }

    public function test_a_guest_is_sent_to_sign_in_when_saving_terms(): void
    {
        $this->put('/admin/content/people/'.$this->entry->id, $this->termBody())->assertRedirect(route('login'));
        $this->post('/admin/content/people', $this->termBody())->assertRedirect(route('login'));
        $this->assertNull($this->entry->fresh()->term_until);
    }
}
