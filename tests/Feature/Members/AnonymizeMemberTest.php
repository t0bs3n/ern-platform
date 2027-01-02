<?php

namespace Tests\Feature\Members;

use App\Assembly\CastBallot;
use App\Assembly\Eligibility;
use App\Conference\AuthorClaims;
use App\Database\DigestStopLink;
use App\Database\SavedSearches;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Members\ProfilePhoto;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\ContentLog;
use App\Models\LectureProposal;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\ProposalFeedback;
use App\Models\Publication;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\TeamSignIn;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Support\LimitKey;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestImages;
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
        $this->assertSame([], array_values(array_diff(array_keys(AnonymizeMember::REFERENCES), $found, AnonymizeMember::WITHOUT_FOREIGN_KEY)));

        foreach (AnonymizeMember::WITHOUT_FOREIGN_KEY as $name) {
            [$table, $column] = explode('.', $name);
            $this->assertArrayHasKey($name, AnonymizeMember::REFERENCES);
            $this->assertTrue(Schema::hasColumn($table, $column), $name.' does not exist.');
            $this->assertNotContains($name, $found, $name.' has a foreign key now: take it out of WITHOUT_FOREIGN_KEY.');
        }
    }

    public function test_ending_empties_refused_user_id_and_its_count_and_keeps_the_mailing(): void
    {
        $member = User::factory()->ordinary()->create();
        $other = User::factory()->ordinary()->create();
        $make = fn (int $refused, int $cursor) => tap((new MemberMailing)->fill(['subject' => 'S', 'body' => 'B'])->forceFill([
            'kind' => 'general', 'status' => MemberMailing::PAUSED, 'pause_reason' => 'mail-server', 'paused_at' => now(),
            'refused_user_id' => $refused, 'refused_runs' => 2, 'cursor_user_id' => $cursor,
        ]))->save();
        $mine = $make($member->id, 77);
        $theirs = $make($other->id, 78);
        DB::table('member_mailings')->update(['updated_at' => '2026-01-01 10:00:00']);

        app(AnonymizeMember::class)($member, now());

        $row = $mine->fresh();
        $this->assertNull($row->refused_user_id);
        $this->assertSame(0, (int) $row->refused_runs);
        $this->assertSame(MemberMailing::PAUSED, $row->status);
        $this->assertSame('mail-server', $row->pause_reason);
        $this->assertSame(77, (int) $row->cursor_user_id);
        $this->assertSame('2026-01-01 10:00:00', $row->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame($other->id, $theirs->fresh()->refused_user_id);
        $this->assertSame(2, (int) $theirs->fresh()->refused_runs);
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['member_mailings.refused_user_id']);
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
        $member->forceFill(['first_name' => 'Rita', 'approved_at' => now(), 'membership_ended_at' => null, 'institution' => 'Somewhere University (example)'])->save();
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
        (new MemberMailingFailure)->forceFill(['mailing_id' => $mailing->id, 'user_id' => $member->id])->save();
        (new MemberMailingFailure)->forceFill(['mailing_id' => $mailing->id, 'user_id' => $other->id])->save();

        app(AnonymizeMember::class)($member, now());

        $this->assertSame([$other->id], MemberMailingFailure::query()->pluck('user_id')->all());
        $kept = $mailing->fresh();
        $this->assertNotNull($kept);
        $this->assertSame($member->id, $kept->created_by);
        $this->assertSame($member->id, $kept->sent_by);
        $this->assertSame('delete', AnonymizeMember::REFERENCES['member_mailing_failures.user_id']);
    }

    public function test_ending_a_membership_deletes_the_stop_links(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $token = DigestStopLink::issue($member);
        DigestStopLink::issue($member);
        DigestStopLink::issue($other);

        app(AnonymizeMember::class)($member, now());

        $this->assertSame(0, DB::table('digest_stop_links')->where('user_id', $member->id)->count());
        $this->assertSame(1, DB::table('digest_stop_links')->where('user_id', $other->id)->count());
        $this->assertNull(DigestStopLink::find($token));
        $this->assertSame('delete', AnonymizeMember::REFERENCES['digest_stop_links.user_id']);
    }

    private function memberWithPhoto(): User
    {
        $member = User::factory()->create(['listed_in_directory' => true]);
        app(ProfilePhoto::class)->save($member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $member->forceFill(['show_photo_on_about' => true])->save();

        return $member->fresh();
    }

    public function test_ending_deletes_the_photo_file_after_the_commit_and_clears_the_columns(): void
    {
        Storage::fake('local');
        $member = $this->memberWithPhoto();
        $path = $member->photo_path;
        $this->assertTrue(Storage::disk('local')->exists($path));

        // Inside the transaction (while the member row is saved) the file is still there.
        $seen = null;
        User::saved(function () use ($path, &$seen) {
            $seen = Storage::disk('local')->exists($path);
        });

        app(AnonymizeMember::class)($member, now());

        $this->assertTrue($seen);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));
        $row = User::whereKey($member->id)->first();
        $this->assertNull($row->photo_path);
        $this->assertNull($row->photo_updated_at);
        $this->assertFalse((bool) $row->show_photo_on_about);
        $this->assertNull(ProfilePhoto::dataUri($row));

        // Applied again (after a restore) with the file already gone: no error.
        app(AnonymizeMember::class)($row, now());
    }

    public function test_a_missing_photo_file_does_not_stop_the_ending(): void
    {
        Storage::fake('local');
        $member = $this->memberWithPhoto();
        Storage::disk('local')->delete($member->photo_path);

        app(AnonymizeMember::class)($member, now());

        $this->assertNotNull(User::whereKey($member->id)->value('membership_ended_at'));
        $this->assertNull(User::whereKey($member->id)->value('photo_path'));
    }

    public function test_a_path_that_is_not_ours_is_cleared_but_its_file_is_never_deleted(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('secret.txt', 'keep me');
        $member = User::factory()->create();
        $member->forceFill(['photo_path' => 'secret.txt'])->save();

        app(AnonymizeMember::class)($member->fresh(), now());

        $this->assertTrue(Storage::disk('local')->exists('secret.txt'));
        $this->assertNull(User::whereKey($member->id)->value('photo_path'));
    }

    public function test_ending_with_a_stale_copy_still_clears_a_photo_saved_in_between(): void
    {
        Storage::fake('local');
        $stale = User::factory()->create(['listed_in_directory' => true]);
        $stale = $stale->fresh();
        $this->assertNull($stale->photo_path);

        $fresh = User::query()->findOrFail($stale->id);
        app(ProfilePhoto::class)->save($fresh, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $this->assertCount(1, Storage::disk('local')->allFiles('photos'));

        app(AnonymizeMember::class)($stale, now());

        $row = User::whereKey($stale->id)->first();
        $this->assertNull($row->photo_path);
        $this->assertNull($row->photo_updated_at);
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));
    }

    public function test_a_rolled_back_ending_keeps_the_file(): void
    {
        Storage::fake('local');
        $member = $this->memberWithPhoto();
        $path = $member->photo_path;

        User::updating(fn () => throw new \RuntimeException('The database refused.'));

        try {
            app(AnonymizeMember::class)($member, now());
            $this->fail('The ending should have failed.');
        } catch (\RuntimeException) {
        }

        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame($path, User::whereKey($member->id)->value('photo_path'));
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

    public function test_the_vote_references_are_listed_as_the_data_model_says(): void
    {
        $expected = [
            'assembly_votes.subject_user_id' => 'unlink', 'assembly_votes.opened_by' => 'keep', 'assembly_votes.closed_by' => 'keep',
            'assembly_votes.confirmed_by' => 'keep', 'assembly_votes.applied_by' => 'keep', 'assembly_candidates.user_id' => 'unlink',
            'assembly_vote_exclusions.user_id' => 'keep', 'assembly_voters.user_id' => 'keep',
        ];
        foreach ($expected as $column => $what) {
            $this->assertSame($what, AnonymizeMember::REFERENCES[$column], $column);
        }
    }

    /** An open vote with one election and one question about the member, as the subject and as a candidate. */
    private function voteSetUp(): array
    {
        $assembly = (new Assembly)->forceFill(['title' => 'Invented', 'format' => Assembly::IN_PERSON, 'timezone' => 'Europe/Berlin', 'starts_at' => now(), 'place' => 'Hall', 'agenda' => 'A', 'status' => Assembly::OPEN]);
        $assembly->save();
        $member = User::factory()->ordinary()->create(['first_name' => 'Vera', 'last_name' => 'Invented']);
        $other = User::factory()->ordinary()->create();
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $about = (new AssemblyVote)->forceFill([
            'assembly_id' => $assembly->id, 'position' => 1, 'kind' => 'question', 'topic' => 'expulsion', 'title' => 'Invented question about a member', 'majority' => 'three_quarters',
            'status' => AssemblyVote::OPEN, 'subject_user_id' => $member->id, 'opened_by' => $admin->id,
        ]);
        $about->save();
        $election = (new AssemblyVote)->forceFill([
            'assembly_id' => $assembly->id, 'position' => 2, 'kind' => 'election', 'topic' => 'general', 'title' => 'Board (invented)', 'places' => 1, 'majority' => 'simple', 'status' => AssemblyVote::OPEN,
        ]);
        $election->save();
        $candidate = (new AssemblyCandidate)->forceFill(['vote_id' => $election->id, 'user_id' => $member->id, 'name' => 'Vera Invented', 'position' => 1]);
        $candidate->save();
        $row = (new AssemblyAttendance)->forceFill(['assembly_id' => $assembly->id, 'user_id' => $member->id, 'name' => 'Vera Invented', 'kind' => 'ordinary', 'checked_in_at' => now()]);
        $row->save();

        return [$assembly, $member, $other, $admin, $about, $election, $candidate];
    }

    public function test_the_subject_and_the_candidate_are_unlinked_and_the_candidate_name_stays(): void
    {
        [, $member, , $admin, $about, , $candidate] = $this->voteSetUp();

        app(AnonymizeMember::class)($member, now());

        $about = $about->fresh();
        $this->assertNull($about->subject_user_id);
        $this->assertSame('Invented question about a member', $about->title);
        $this->assertSame($admin->id, $about->opened_by);
        $candidate = $candidate->fresh();
        $this->assertNull($candidate->user_id);
        $this->assertSame('Vera Invented', $candidate->name);
    }

    public function test_the_voter_row_and_the_exclusion_stay_and_the_counts_still_match(): void
    {
        [$assembly, $member, $other, , $about, $election] = $this->voteSetUp();
        $other->forceFill(['membership_kind' => 'ordinary'])->save();
        $row = (new AssemblyAttendance)->forceFill(['assembly_id' => $assembly->id, 'user_id' => $other->id, 'name' => 'Other Invented', 'kind' => 'ordinary', 'checked_in_at' => now()]);
        $row->save();
        $caster = app(CastBallot::class);
        $this->assertNull($caster->election($member, $election, []));
        $this->assertNull($caster->election($other, $election, []));
        DB::table('assembly_vote_exclusions')->insert(['vote_id' => $about->id, 'user_id' => $member->id]);
        $updated = DB::table('assembly_votes')->where('id', $election->id)->value('updated_at');

        app(AnonymizeMember::class)($member, now());

        $this->assertSame(2, DB::table('assembly_voters')->where('vote_id', $election->id)->count());
        $this->assertSame(2, DB::table('assembly_ballots')->where('vote_id', $election->id)->count());
        $this->assertSame(1, DB::table('assembly_vote_exclusions')->where('vote_id', $about->id)->count());
        $this->assertSame($updated, DB::table('assembly_votes')->where('id', $election->id)->value('updated_at'));
    }

    public function test_an_anonymized_member_cannot_vote(): void
    {
        [, $member, , , $about, $election] = $this->voteSetUp();
        app(AnonymizeMember::class)($member, now());

        $this->assertSame(Eligibility::NOT_ORDINARY, app(Eligibility::class)->check($member->fresh(), $election->fresh()));
        $this->assertSame(Eligibility::NOT_ORDINARY, app(CastBallot::class)->election($member->fresh(), $election, []));
        $this->assertSame(0, DB::table('assembly_voters')->count());
    }

    public function test_unopposed_candidate_unlinked_keeps_name_and_result(): void
    {
        [$assembly, $member] = $this->voteSetUp();
        $solo = (new AssemblyVote)->forceFill([
            'assembly_id' => $assembly->id, 'position' => 3, 'kind' => 'question', 'topic' => 'election', 'title' => 'Auditor (example)', 'places' => 1, 'majority' => 'simple',
            'status' => AssemblyVote::CONFIRMED, 'yes_count' => 3, 'no_count' => 1, 'abstain_count' => 0, 'ballots_count' => 4, 'passed' => true,
        ]);
        $solo->save();
        $candidate = (new AssemblyCandidate)->forceFill(['vote_id' => $solo->id, 'user_id' => $member->id, 'name' => 'Vera Invented', 'position' => 1, 'votes' => 3, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED]);
        $candidate->save();

        app(AnonymizeMember::class)($member, now());

        $candidate = $candidate->fresh();
        $this->assertNull($candidate->user_id);
        $this->assertSame(['Vera Invented', 3, 1, AssemblyCandidate::ELECTED], [$candidate->name, (int) $candidate->votes, (int) $candidate->rank, $candidate->outcome]);
        $this->assertTrue((bool) $solo->fresh()->passed);
    }

    public function test_ending_a_membership_deletes_claims_and_links(): void
    {
        $conference = Conference::factory()->create(['status' => 'past']);
        $abstract = ConferenceAbstract::factory()->make(['authors' => ['Anna Berg', 'Carl Dahl']]);
        $abstract->conference_id = $conference->id;
        $abstract->status = 'published';
        $abstract->save();
        $leaving = User::factory()->create(['listed_in_directory' => true]);
        $staying = User::factory()->create(['listed_in_directory' => true]);
        foreach ([[$leaving, 0], [$staying, 1]] as [$member, $position]) {
            (new ConferenceAbstractClaim)->forceFill([
                'conference_abstract_id' => $abstract->id, 'user_id' => $member->id, 'author_position' => $position,
                'author_name' => $abstract->authors[$position], 'note' => 'A private note', 'status' => 'confirmed',
                'confirmed_position' => $position, 'decided_at' => now(),
            ])->save();
        }
        $this->assertSame(2, ConferenceAbstractClaim::count());

        app(AnonymizeMember::class)($leaving, now());

        $this->assertSame(0, DB::table('conference_abstract_claims')->where('user_id', $leaving->id)->count());
        $this->assertSame(1, DB::table('conference_abstract_claims')->where('user_id', $staying->id)->count());
        $this->assertSame([1], array_keys(AuthorClaims::links($abstract->fresh())));
        $this->assertSame('delete', AnonymizeMember::REFERENCES['conference_abstract_claims.user_id']);

        // After a restore the claim is back with the old row: ending it again deletes it again.
        (new ConferenceAbstractClaim)->forceFill([
            'conference_abstract_id' => $abstract->id, 'user_id' => $leaving->id, 'author_position' => 0, 'author_name' => 'Anna Berg',
            'note' => null, 'status' => 'open',
        ])->save();
        app(AnonymizeMember::class)($leaving->fresh(), now());
        $this->assertSame(0, DB::table('conference_abstract_claims')->where('user_id', $leaving->id)->count());
    }

    public function test_ending_a_membership_empties_reviewer_id_and_keeps_the_review_and_assigned_by(): void
    {
        $leaving = User::factory()->withRoles(Role::Reviewer)->create();
        $staying = User::factory()->withRoles(Role::Reviewer)->create();
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $submission = Submission::factory()->create();
        $done = SubmissionReview::factory()->done('revise')->create(['submission_id' => $submission->id, 'reviewer_id' => $leaving->id, 'assigned_by' => $team->id]);
        $open = SubmissionReview::factory()->create(['submission_id' => Submission::factory()->create()->id, 'reviewer_id' => $leaving->id, 'assigned_by' => $team->id]);
        $other = SubmissionReview::factory()->create(['submission_id' => $submission->id, 'reviewer_id' => $staying->id, 'assigned_by' => $team->id]);

        app(AnonymizeMember::class)($leaving, now());

        $done = $done->fresh();
        $this->assertNull($done->reviewer_id);
        $this->assertSame('done', $done->status);
        $this->assertSame('revise', $done->recommendation);
        $this->assertSame('An invented comment about the abstract.', $done->comments);
        $this->assertSame($team->id, $done->assigned_by);
        $this->assertNull($open->fresh()->reviewer_id);
        $this->assertSame('open', $open->fresh()->status);
        $this->assertSame($staying->id, $other->fresh()->reviewer_id);
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['submission_reviews.reviewer_id']);
        $this->assertSame('keep', AnonymizeMember::REFERENCES['submission_reviews.assigned_by']);

        // The team member who asked the reviewer leaves: the id is only a number that points nowhere (the key empties it).
        app(AnonymizeMember::class)($team, now());
        $this->assertSame($team->id, $done->fresh()->assigned_by);
    }

    public function test_the_final_editor_who_leaves_stays_as_an_id_on_a_saved_decision(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $row = SubmissionDecision::factory()->create(['decided_by' => $editor->id, 'feedback' => 'An invented note.']);

        app(AnonymizeMember::class)($editor, now());

        $this->assertSame('keep', AnonymizeMember::REFERENCES['submission_decisions.decided_by']);
        $this->assertSame($editor->id, $row->fresh()->decided_by);
        $this->assertSame('An invented note.', $row->fresh()->feedback);
    }

    public function test_the_member_who_pressed_send_all_stays_as_an_id_on_the_row(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $row = SubmissionDecision::factory()->create(['send_requested_at' => now(), 'send_requested_by' => $editor->id]);

        app(AnonymizeMember::class)($editor, now());

        $this->assertSame('keep', AnonymizeMember::REFERENCES['submission_decisions.send_requested_by']);
        $this->assertSame($editor->id, $row->fresh()->send_requested_by);
    }

    /** R1-83: every row of somebody else stays exactly as it is, in every table where the leaving member has one too. */
    public function test_ending_a_membership_changes_nothing_of_another_member(): void
    {
        [$assembly, $member, $other, , , $election] = $this->voteSetUp();
        $conference = Conference::factory()->create();
        $talk = ConferenceAbstract::factory()->create(['conference_id' => $conference->id]);
        foreach ([$member, $other] as $i => $person) {
            (new AssemblyVote)->forceFill(['assembly_id' => $assembly->id, 'position' => 5 + $i, 'kind' => 'question', 'topic' => 'general', 'title' => 'Invented', 'majority' => 'simple', 'status' => AssemblyVote::DRAFT, 'subject_user_id' => $person->id])->save();
            AssemblyCandidate::query()->where('user_id', $person->id)->delete();
            (new AssemblyCandidate)->forceFill(['vote_id' => $election->id, 'user_id' => $person->id, 'name' => 'Invented '.$i, 'position' => 7 + $i])->save();
            AssemblyAttendance::query()->where('user_id', $person->id)->delete();
            (new AssemblyAttendance)->forceFill(['assembly_id' => $assembly->id, 'user_id' => $person->id, 'name' => 'Invented '.$i, 'kind' => 'ordinary', 'checked_in_at' => now()])->save();
            $submission = Submission::factory()->create(['conference_id' => $conference->id, 'user_id' => $person->id]);
            SubmissionReview::factory()->create(['submission_id' => $submission->id, 'reviewer_id' => $person->id]);
            DB::table('submission_editor_conflicts')->insert(['submission_id' => Submission::factory()->create(['conference_id' => $conference->id])->id, 'user_id' => $person->id]);
            DB::table('conference_abstract_agreements')->insert(['conference_abstract_id' => $talk->id, 'agreed' => true, 'changed_by' => $person->id]);
            LectureProposal::factory()->create(['user_id' => $person->id]);
            $person->savedPublications()->attach(Publication::factory()->create()->id);
            ConferenceAbstractClaim::query()->forceCreate(['conference_abstract_id' => $talk->id, 'user_id' => $person->id, 'author_position' => $i + 1, 'author_name' => 'Invented '.$i, 'status' => 'open']);
        }
        $state = function () use ($other): array {
            $rows = ['users' => DB::table('users')->where('id', $other->id)->get()->toArray()];
            foreach (array_keys(AnonymizeMember::REFERENCES) as $reference) {
                [$table, $column] = explode('.', $reference);
                $rows[$reference] = DB::table($table)->where($column, $other->id)->get()->toArray();
            }

            return array_filter($rows);
        };
        $before = $state();
        foreach (['assembly_votes.subject_user_id', 'assembly_candidates.user_id', 'assembly_attendance.user_id', 'submissions.user_id', 'submission_reviews.reviewer_id', 'submission_editor_conflicts.user_id', 'lecture_proposals.user_id', 'conference_abstract_claims.user_id', 'conference_abstract_agreements.changed_by'] as $reference) {
            $this->assertArrayHasKey($reference, $before);
        }

        app(AnonymizeMember::class)($member, now());

        $this->assertEquals($before, $state());
        $this->assertSame(0, DB::table('submissions')->where('user_id', $member->id)->count());
    }
}
