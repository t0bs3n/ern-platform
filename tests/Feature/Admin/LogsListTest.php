<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\Publication;
use App\Models\Submission;
use App\Models\TeamSignIn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-39: the read-only Logs list on the System tab. */
class LogsListTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
    }

    private function line(string $model, array $values, string $time): void
    {
        (new $model)->forceFill($values + ['created_at' => $time])->save();
    }

    /** @return list<string> */
    public static function addresses(): array
    {
        return ['/admin/system/logs/members', '/admin/system/logs/database', '/admin/system/logs/content', '/admin/system/logs/sign-ins'];
    }

    public function test_an_admin_sees_each_of_the_four_logs_newest_first(): void
    {
        $this->line(MemberAdminLog::class, ['action' => 'list_exported', 'actor_id' => $this->admin->id], '2026-01-01 10:00:00');
        $this->line(MemberAdminLog::class, ['action' => 'two_factor_removed', 'actor_id' => $this->admin->id], '2026-02-01 10:00:00');
        $this->line(DatabaseLog::class, ['action' => 'added', 'actor_id' => $this->admin->id], '2026-01-01 10:00:00');
        $this->line(DatabaseLog::class, ['action' => 'hidden', 'actor_id' => $this->admin->id], '2026-02-01 10:00:00');
        $this->line(ContentLog::class, ['kind' => 'page', 'item_id' => 3, 'action' => 'edited', 'actor_id' => $this->admin->id], '2026-01-01 10:00:00');
        $this->line(ContentLog::class, ['kind' => 'news', 'item_id' => 4, 'action' => 'deleted', 'actor_id' => $this->admin->id], '2026-02-01 10:00:00');
        $this->line(TeamSignIn::class, ['member_id' => $this->admin->id, 'network_hash' => str_repeat('a', 64)], '2026-01-01 10:00:00');
        $this->line(TeamSignIn::class, ['member_id' => $this->admin->id, 'network_hash' => str_repeat('b', 64)], '2026-02-01 10:00:00');

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSeeInOrder(['Removed the two-factor sign-in of', 'Exported the member list']);
        $this->actingAs($this->admin)->get('/admin/system/logs/database')->assertOk()
            ->assertSeeInOrder(['Hid', 'Added']);
        $this->actingAs($this->admin)->get('/admin/system/logs/content')->assertOk()
            ->assertSeeInOrder(['Deleted news post 4', 'Edited page 3']);
        $this->actingAs($this->admin)->get('/admin/system/logs/sign-ins')->assertOk()
            ->assertSeeInOrder(['1 February 2026, 10:00 UTC', '1 January 2026, 10:00 UTC'])
            ->assertSee('Signed in');
    }

    public function test_the_members_log_names_actor_and_member_and_the_role(): void
    {
        $member = User::factory()->create(['first_name' => 'Lukas', 'last_name' => 'Brandt']);
        MemberAdminLog::write(MemberAdminLog::ROLE_GIVEN, $this->admin->id, $member->id, Role::Editor->value);

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('Ann Admin')
            ->assertSee('Gave the role Editor to')
            ->assertSee('Lukas Brandt')
            ->assertSee('/admin/members/'.$member->id, false);
    }

    public function test_a_line_without_actor_says_the_platform(): void
    {
        MemberAdminLog::write(MemberAdminLog::ADMIN_CREATED, null, $this->admin->id, Role::Admin->value);

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('The platform')
            ->assertSee('Created the first admin:');
    }

    public function test_the_import_and_invitation_lines_read_in_plain_words_with_their_counts(): void
    {
        MemberAdminLog::write(MemberAdminLog::MEMBERS_IMPORTED, null, null, null, 'rows:300');
        MemberAdminLog::write(MemberAdminLog::INVITATIONS_SENT, null, null, null, 'rows:50');

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('Imported members from the old member list')
            ->assertSee('(300 rows)')
            ->assertSee('Sent invitations to imported members')
            ->assertSee('(50 rows)');
    }

    public function test_an_ended_actor_and_an_ended_member_show_as_a_member_who_has_since_left(): void
    {
        $actor = User::factory()->create(['first_name' => 'Oldactor', 'last_name' => 'Name']);
        $member = User::factory()->create(['first_name' => 'Oldmember', 'last_name' => 'Name']);
        MemberAdminLog::write(MemberAdminLog::MEMBERSHIP_ENDED, $actor->id, $member->id);
        // The names stay in the database here on purpose: the page must decide by the end time, not by empty names.
        $actor->forceFill(['membership_ended_at' => now()])->save();
        $member->forceFill(['membership_ended_at' => now()])->save();

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('A member who has since left')
            ->assertDontSee('Oldactor')
            ->assertDontSee('Oldmember')
            ->assertDontSee('/admin/members/'.$actor->id, false)
            ->assertDontSee('/admin/members/'.$member->id, false);
    }

    public function test_the_sign_in_list_never_shows_the_network_value(): void
    {
        $hash = hash('sha256', 'a network');
        TeamSignIn::write($this->admin->id, $hash);

        $this->actingAs($this->admin)->get('/admin/system/logs/sign-ins')->assertOk()
            ->assertSee('Ann Admin')
            ->assertDontSee($hash)
            ->assertDontSee(substr($hash, 0, 12));
    }

    public function test_fifty_lines_a_page_and_the_next_page_holds_the_rest(): void
    {
        for ($i = 1; $i <= 51; $i++) {
            ContentLog::write(ContentLog::KIND_PAGE, ContentLog::EDITED, $this->admin->id, 1000 + $i);
        }

        $first = $this->actingAs($this->admin)->get('/admin/system/logs/content')->assertOk();
        $first->assertSee('Edited page 1051')->assertDontSee('Edited page 1001')->assertSee('Next');
        $this->assertSame(50, substr_count($first->getContent(), 'Edited page 10'));

        $this->actingAs($this->admin)->get('/admin/system/logs/content?page=2')->assertOk()
            ->assertSee('Edited page 1001')->assertDontSee('Edited page 1051')->assertSee('Previous');
    }

    public function test_names_are_escaped(): void
    {
        $member = User::factory()->create(['first_name' => '<b>Bold</b>', 'last_name' => 'Name']);
        MemberAdminLog::write(MemberAdminLog::TWO_FACTOR_REMOVED, $this->admin->id, $member->id);

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('&lt;b&gt;Bold&lt;/b&gt; Name', false)
            ->assertDontSee('<b>Bold</b>', false);
    }

    public function test_an_unknown_action_word_is_shown_as_it_is_and_escaped(): void
    {
        $this->line(MemberAdminLog::class, ['action' => '<i>odd</i>'], '2026-01-01 10:00:00');

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('&lt;i&gt;odd&lt;/i&gt;', false)->assertDontSee('<i>odd</i>', false);
    }

    public function test_the_database_log_links_an_entry_that_still_exists(): void
    {
        $publication = Publication::factory()->create();
        DatabaseLog::write(DatabaseLog::EDITED, $this->admin->id, $publication->id);
        DatabaseLog::write(DatabaseLog::LIST_CHANGED, $this->admin->id, null, null, 'list 3 renamed');

        $this->actingAs($this->admin)->get('/admin/system/logs/database')->assertOk()
            ->assertSee('/admin/database/entries/'.$publication->id, false)
            ->assertSee('Edited')
            ->assertSee('Changed a reading list')
            ->assertSee('list 3 renamed');
    }

    public function test_logs_redirects_to_the_members_log(): void
    {
        $this->actingAs($this->admin)->get('/admin/system/logs')->assertRedirect('/admin/system/logs/members');
    }

    public function test_an_unknown_log_is_404(): void
    {
        $this->actingAs($this->admin)->get('/admin/system/logs/secrets')->assertNotFound();
    }

    public function test_an_empty_log_says_no_lines_yet(): void
    {
        foreach (self::addresses() as $address) {
            $this->actingAs($this->admin)->get($address)->assertOk()->assertSee('No lines yet.');
        }
        $this->actingAs($this->admin)->get('/admin/system/logs/members?page=abc')->assertOk()->assertSee('No lines yet.');
        $this->actingAs($this->admin)->get('/admin/system/logs/members?page=99')->assertOk()->assertSee('No lines yet.');
    }

    public function test_a_member_is_refused_with_403(): void
    {
        $member = User::factory()->create();
        foreach (['/admin/system/logs', ...self::addresses()] as $address) {
            $this->actingAs($member)->get($address)->assertForbidden();
        }
    }

    public function test_an_editor_is_refused_with_403(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        foreach (['/admin/system/logs', ...self::addresses()] as $address) {
            $this->actingAs($editor)->get($address)->assertForbidden();
        }
    }

    /** @return array<string, array{Role}> */
    public static function rolesWithoutAdmin(): array
    {
        return [
            'reviewer' => [Role::Reviewer], 'final editor' => [Role::FinalEditor], 'conference team' => [Role::ConferenceTeam],
            'Database Lead' => [Role::DatabaseLead], 'lecture team' => [Role::LectureTeam],
        ];
    }

    #[DataProvider('rolesWithoutAdmin')]
    public function test_every_role_without_admin_is_refused_with_403(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();
        foreach (self::addresses() as $address) {
            $this->actingAs($user)->get($address)->assertForbidden();
        }
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        foreach (['/admin/system/logs', ...self::addresses()] as $address) {
            $this->get($address)->assertRedirect('/members/sign-in');
        }
    }

    public function test_an_admin_whose_admin_role_was_removed_is_refused_at_the_next_click(): void
    {
        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk();
        $this->admin->roles()->where('role', Role::Admin->value)->delete();

        $this->actingAs($this->admin->fresh())->get('/admin/system/logs/members')->assertForbidden();
    }

    public function test_an_admin_without_two_factor_is_sent_to_the_setup_page(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->withoutTwoFactor()->create();

        $this->actingAs($admin)->get('/admin/system/logs/members')->assertRedirect('/members/two-factor');
    }

    public function test_the_system_page_links_to_the_logs(): void
    {
        $this->actingAs($this->admin)->get('/admin/system')->assertOk()
            ->assertSee('/admin/system/logs', false)->assertSee('Logs');
    }

    public function test_the_logs_page_is_read_only(): void
    {
        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()->assertDontSee('<form', false);
        $this->actingAs($this->admin)->post('/admin/system/logs/members')->assertStatus(405);
    }

    public function test_an_admin_sees_no_line_about_their_own_submission_but_another_admin_does(): void
    {
        $linked = Submission::factory()->create(['user_id' => $this->admin->id, 'email' => 'other@example.test']);
        $byAddress = Submission::factory()->create(['user_id' => null, 'email' => strtoupper($this->admin->email)]);
        $foreign = Submission::factory()->create(['user_id' => null, 'email' => 'someone@example.test']);
        $reviewer = User::factory()->create(['first_name' => 'Rita', 'last_name' => 'Reviewer']);
        foreach ([$linked, $byAddress, $foreign] as $submission) {
            $this->line(ContentLog::class, ['kind' => 'submission', 'item_id' => $submission->id, 'action' => ContentLog::REVIEWED, 'actor_id' => $reviewer->id], '2026-01-01 10:00:00');
            // The same number of another kind stays.
            $this->line(ContentLog::class, ['kind' => 'news', 'item_id' => $submission->id, 'action' => 'deleted', 'actor_id' => $reviewer->id], '2026-01-01 10:00:00');
        }
        // This line holds a count, which can equal the number of the own submission.
        $this->line(ContentLog::class, ['kind' => 'submission', 'item_id' => $linked->id, 'action' => ContentLog::DELETED_BY_RULE, 'actor_id' => null], '2026-01-01 10:00:00');

        $page = $this->actingAs($this->admin)->get('/admin/system/logs/content')->assertOk()
            ->assertSee('Saved a review of submission '.$foreign->id)
            ->assertDontSee('Saved a review of submission '.$linked->id)
            ->assertDontSee('Saved a review of submission '.$byAddress->id)
            ->assertSee('Deleted '.$linked->id.' old submission(s) by the keeping rules');
        foreach ([$linked, $byAddress, $foreign] as $submission) {
            $page->assertSee('Deleted news post '.$submission->id);
        }

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system/logs/content')->assertOk()
            ->assertSee('Saved a review of submission '.$linked->id)->assertSee('Saved a review of submission '.$byAddress->id);
    }
}
