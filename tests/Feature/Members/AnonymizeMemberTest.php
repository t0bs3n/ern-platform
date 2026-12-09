<?php

namespace Tests\Feature\Members;

use App\Database\SavedSearches;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\ContentLog;
use App\Models\LectureProposal;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\ProposalFeedback;
use App\Models\Publication;
use App\Models\TeamSignIn;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Support\LimitKey;
use App\Teaching\ProposalLink;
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

    public function test_ending_a_membership_clears_the_kind_and_the_honorary_mark(): void
    {
        $member = User::factory()->ordinary()->honorary()->create();

        app(AnonymizeMember::class)($member, now());

        $row = DB::table('users')->find($member->id);
        $this->assertNull($row->membership_kind);
        $this->assertSame(0, (int) $row->honorary);
    }

    public function test_ending_a_membership_clears_the_post_switch_and_its_time(): void
    {
        $member = User::factory()->byPost()->create();

        app(AnonymizeMember::class)($member, now());

        $row = DB::table('users')->find($member->id);
        $this->assertSame(0, (int) $row->invite_by_post);
        $this->assertNull($row->invite_by_post_at);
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

    public function test_ending_a_membership_keeps_the_proposals_without_user_id_and_their_private_link_works(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id, 'step' => 1, 'title' => 'An invented lecture title']);
        $token = ProposalLink::issue($proposal);
        $theirs = LectureProposal::factory()->create(['user_id' => $other->id]);
        $clock = $proposal->fresh()->step_changed_at;

        app(AnonymizeMember::class)($member, now());

        $kept = $proposal->fresh();
        $this->assertNotNull($kept);
        $this->assertNull($kept->user_id);
        $this->assertSame('An invented lecture title', $kept->title);
        $this->assertEquals($clock, $kept->step_changed_at);
        $this->assertSame($other->id, $theirs->fresh()->user_id);
        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertSee('An invented lecture title');
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['lecture_proposals.user_id']);
    }

    public function test_the_owner_and_the_feedback_author_are_kept(): void
    {
        $member = User::factory()->withRoles(Role::LectureTeam)->create();
        $proposal = LectureProposal::factory()->create(['owner_id' => $member->id]);
        $feedback = ProposalFeedback::factory()->create(['lecture_proposal_id' => $proposal->id, 'sent_by' => $member->id]);

        app(AnonymizeMember::class)($member, now());

        $this->assertSame($member->id, $proposal->fresh()->owner_id);
        $this->assertSame($member->id, $feedback->fresh()->sent_by);
    }

    public function test_ending_a_membership_deletes_the_members_mailing_failures_and_keeps_the_mailing(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $mailing = (new MemberMailing)->fill(['subject' => 'Invented subject', 'body' => 'Invented text'])
            ->forceFill(['kind' => 'general', 'status' => 'sent', 'created_by' => $member->id, 'sent_by' => $member->id]);
        $mailing->save();
        MemberMailingFailure::create(['mailing_id' => $mailing->id, 'user_id' => $member->id]);
        MemberMailingFailure::create(['mailing_id' => $mailing->id, 'user_id' => $other->id]);

        app(AnonymizeMember::class)($member, now());

        $this->assertSame([$other->id], MemberMailingFailure::query()->pluck('user_id')->all());
        $kept = $mailing->fresh();
        $this->assertNotNull($kept);
        $this->assertSame($member->id, $kept->created_by);
        $this->assertSame($member->id, $kept->sent_by);
        $this->assertSame('delete', AnonymizeMember::REFERENCES['member_mailing_failures.user_id']);
    }

    public function test_the_attendance_link_is_emptied_and_the_copied_name_and_the_adding_admin_stay(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $member = User::factory()->ordinary()->create();
        $assembly = (new Assembly)->forceFill(['title' => 'Invented', 'format' => 'online', 'starts_at' => now(), 'agenda' => 'One', 'status' => 'open']);
        $assembly->save();
        $row = (new AssemblyAttendance)->forceFill(['assembly_id' => $assembly->id, 'user_id' => $member->id, 'name' => 'Invented Person', 'kind' => 'ordinary', 'checked_in_at' => now(), 'added_by' => $admin->id]);
        $row->save();

        app(AnonymizeMember::class)($admin, now());
        app(AnonymizeMember::class)($member, now());

        $row = $row->fresh();
        $this->assertNull($row->user_id);
        $this->assertSame('Invented Person', $row->name);
        $this->assertSame('ordinary', $row->kind);
        $this->assertSame($admin->id, $row->added_by);
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['assembly_attendance.user_id']);
        $this->assertSame('keep', AnonymizeMember::REFERENCES['assembly_attendance.added_by']);
    }
}
