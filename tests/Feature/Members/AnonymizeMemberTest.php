<?php

namespace Tests\Feature\Members;

use App\Database\SavedSearches;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\ContentLog;
use App\Models\Publication;
use App\Models\TeamSignIn;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Support\LimitKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The class that ends a membership and that R1-32 runs again after a restore (R1-31). */
class AnonymizeMemberTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_users_column_is_either_cleared_or_listed_as_replaced(): void
    {
        $named = array_merge(AnonymizeMember::CLEARED_COLUMNS, AnonymizeMember::REPLACED_COLUMNS);

        $this->assertSame([], array_values(array_diff(Schema::getColumnListing('users'), $named)), 'A new users column must be sorted into one of the two lists of AnonymizeMember.');
        $this->assertSame([], array_values(array_diff($named, Schema::getColumnListing('users'))), 'AnonymizeMember names a column that does not exist.');
        $this->assertSame([], array_values(array_intersect(AnonymizeMember::CLEARED_COLUMNS, AnonymizeMember::REPLACED_COLUMNS)));
    }

    public function test_every_foreign_key_to_users_is_listed(): void
    {
        $found = [];
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if ($key['foreign_table'] === 'users') {
                    foreach ($key['columns'] as $column) {
                        $found[] = $table['name'].'.'.$column;
                    }
                }
            }
        }

        $this->assertNotEmpty($found);
        $this->assertSame([], array_values(array_diff($found, array_keys(AnonymizeMember::REFERENCES))), 'A new reference to users must be added to AnonymizeMember::REFERENCES, with what happens to it.');
        $this->assertSame([], array_values(array_diff(array_keys(AnonymizeMember::REFERENCES), $found)));
    }

    public function test_it_is_idempotent_and_works_on_a_row_restored_with_roles_and_saved_items(): void
    {
        config(['session.driver' => 'database']);
        $member = User::factory()->withRoles(Role::Editor)->create(['first_name' => 'Rita', 'institution' => 'Somewhere University (example)']);
        $publication = Publication::factory()->create();
        $member->savedPublications()->attach($publication->id);
        app(SavedSearches::class)->add($member, PublicationQuery::fromArray(['q' => 'stress']));
        $at = now();

        app(AnonymizeMember::class)($member, $at);
        $once = (array) DB::table('users')->find($member->id);

        // As after a restore: the old row is back with roles, saved items, a session and a profile.
        $member->forceFill(['first_name' => 'Rita', 'approved_at' => now(), 'institution' => 'Somewhere University (example)'])->save();
        $member->giveRole(Role::Member);
        $member->savedPublications()->attach($publication->id);
        app(SavedSearches::class)->add($member, PublicationQuery::fromArray(['q' => 'stress']));
        DB::table('sessions')->insert(['id' => 's-1', 'user_id' => $member->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        app(AnonymizeMember::class)($member->fresh(), $at);
        $twice = (array) DB::table('users')->find($member->id);

        $this->assertSame(0, DB::table('user_roles')->where('user_id', $member->id)->count());
        $this->assertSame(0, DB::table('saved_publications')->where('user_id', $member->id)->count());
        $this->assertSame(0, DB::table('saved_searches')->where('user_id', $member->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count());
        foreach (['first_name', 'last_name', 'email', 'slug', 'institution', 'approved_at', 'membership_ended_at'] as $column) {
            $this->assertSame($once[$column], $twice[$column], $column);
        }
        $this->assertSame('', $twice['first_name']);
        $this->assertNull($twice['institution']);
        $this->assertNull($twice['approved_at']);
    }

    public function test_is_approved_is_false_when_membership_ended_at_is_set_even_with_approved_at(): void
    {
        $member = User::factory()->withRoles(Role::Editor, Role::Admin)->create();
        $this->assertTrue($member->isApproved());

        $member->forceFill(['membership_ended_at' => now()])->save();
        $member = $member->fresh();

        $this->assertFalse($member->isApproved());
        $this->assertTrue($member->isEnded());
        $this->assertFalse($member->hasRole(Role::Member));
        $this->assertFalse($member->hasRole(Role::Admin));
        foreach (['use-member-area', 'administer', 'manage-members', 'edit-content'] as $gate) {
            $this->assertFalse(Gate::forUser($member)->allows($gate), $gate);
        }
        $this->actingAs($member)->get('/members')->assertForbidden();
    }

    public function test_ending_a_membership_keeps_content_log_and_sign_in_rows(): void
    {
        $member = User::factory()->withRoles(Role::Editor)->create();
        ContentLog::write(ContentLog::KIND_PAGE, ContentLog::EDITED, $member->id, 1);
        TeamSignIn::write($member->id, LimitKey::hash('team-sign-in', '203.0.113.7'));

        app(AnonymizeMember::class)($member, now());

        $this->assertDatabaseHas('content_log', ['actor_id' => $member->id, 'item_id' => 1]);
        $this->assertDatabaseHas('team_sign_ins', ['member_id' => $member->id]);
    }
}
