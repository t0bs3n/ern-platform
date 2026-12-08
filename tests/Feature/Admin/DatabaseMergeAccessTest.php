<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-20: who may open the four addresses of the merge. */
class DatabaseMergeAccessTest extends TestCase
{
    use RefreshDatabase;

    private Publication $a;

    private Publication $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Publication::factory()->create(['title' => 'Stress in esports', 'authors' => 'Scholz, T.', 'year' => 2022]);
        $this->b = Publication::factory()->create(['title' => 'Stress in esports', 'authors' => 'Scholz, T.', 'year' => 2022]);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'list' => ['get', 'list'],
            'compare' => ['get', 'compare'],
            'confirm' => ['get', 'confirm'],
            'merge' => ['post', 'merge'],
        ];
    }

    private function url(string $name): string
    {
        return match ($name) {
            'list' => '/admin/database/duplicates',
            'compare' => '/admin/database/duplicates/'.$this->a->id.'/'.$this->b->id,
            'confirm' => '/admin/database/duplicates/'.$this->a->id.'/into/'.$this->b->id,
            'merge' => '/admin/database/duplicates/'.$this->a->id.'/into/'.$this->b->id,
        };
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function untouched(): void
    {
        $this->assertSame(Publication::PUBLISHED, $this->a->fresh()->status);
        $this->assertNull($this->a->fresh()->merged_into_id);
        $this->assertDatabaseCount('database_log', 0);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $name): void
    {
        $this->{$method}($this->url($name))->assertRedirect('/members/sign-in');
        $this->untouched();
    }

    #[DataProvider('addresses')]
    public function test_member_editor_reviewer_lecture_team_conference_team_and_final_editor_get_403_and_nothing_changes(string $method, string $name): void
    {
        $users = [User::factory()->create(), ...array_map(fn (Role $r) => User::factory()->withRoles($r)->create(), [
            Role::Editor, Role::Reviewer, Role::LectureTeam, Role::ConferenceTeam, Role::FinalEditor,
        ])];
        $this->assertCount(6, $users);
        foreach ($users as $user) {
            $this->actingAs($user)->{$method}($this->url($name))->assertForbidden();
        }
        $this->untouched();
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_database_lead_gets_403(string $method, string $name): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create(['approved_at' => null]);
        $this->actingAs($lead)->{$method}($this->url($name))->assertForbidden();
        $this->untouched();
    }

    #[DataProvider('addresses')]
    public function test_a_wrong_role_gets_403_even_with_a_fresh_password_check(string $method, string $name): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $this->fresh()->actingAs($editor)->{$method}($this->url($name))->assertForbidden();
        $this->untouched();
    }

    #[DataProvider('addresses')]
    public function test_the_database_lead_and_an_admin_are_let_in(string $method, string $name): void
    {
        foreach ([User::factory()->withRoles(Role::DatabaseLead)->create(), User::factory()->withRoles(Role::Admin)->create()] as $user) {
            $response = $this->fresh()->actingAs($user)->{$method}($this->url($name));
            if ($method === 'get') {
                $response->assertOk();
            } else {
                // The merge redirects back into the Duplicates area, never to sign-in or the password check.
                $response->assertRedirect();
                $this->assertStringContainsString('/admin/database/duplicates', (string) $response->headers->get('Location'), $name);
            }
            $response->assertSessionMissing('errors');
        }
        $this->fresh()->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create())->get($this->url('list'))->assertOk();
    }

    #[DataProvider('addresses')]
    public function test_confirm_and_merge_ask_for_the_password_when_the_check_is_old_and_nothing_is_merged(string $method, string $name): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $old = $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($lead);
        $response = $old->{$method}($this->url($name));

        if (in_array($name, ['confirm', 'merge'], true)) {
            $response->assertRedirect('/members/confirm-password');
        } else {
            $response->assertOk();
        }
        $this->untouched();
    }

    public function test_non_numeric_and_unknown_ids_give_404(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        foreach (['/admin/database/duplicates/x/'.$this->b->id, '/admin/database/duplicates/'.$this->a->id.'/9999', '/admin/database/duplicates/9999/'.$this->b->id,
            '/admin/database/duplicates/abc/into/'.$this->b->id, '/admin/database/duplicates/'.$this->a->id.'/into/9999', '/admin/database/duplicates/9999/into/'.$this->b->id] as $url) {
            $this->fresh()->actingAs($lead)->get($url)->assertNotFound();
        }
        $this->fresh()->actingAs($lead)->post('/admin/database/duplicates/9999/into/'.$this->b->id)->assertNotFound();
        $this->fresh()->actingAs($lead)->post('/admin/database/duplicates/'.$this->a->id.'/into/abc')->assertNotFound();
        $this->untouched();
    }

    public function test_merging_needs_the_csrf_token(): void
    {
        $this->app->instance('env', 'staging');
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->fresh()->actingAs($lead)->post($this->url('merge'))->assertStatus(419);
        $this->assertSame(Publication::PUBLISHED, $this->a->fresh()->status);
        $this->assertSame(0, DatabaseLog::count());
    }
}
