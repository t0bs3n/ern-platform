<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\ProposalFeedback;
use App\Models\SeriesLecture;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R3-14: the tables of the proposals. All people and texts are invented. */
class ProposalDataTest extends TestCase
{
    use RefreshDatabase;

    private function unit(?int $proposal, string $slug): int
    {
        return DB::table('teaching_units')->insertGetId([
            'slug' => $slug, 'title' => 'T', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'draft', 'lecture_proposal_id' => $proposal, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_tables_have_every_column_of_the_data_model(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'lecture_series_id', 'user_id', 'source', 'token_hash', 'title', 'description', 'level', 'format', 'outcomes', 'name',
            'email', 'expertise', 'materials_offer', 'support_wish', 'availability', 'timezone_note', 'step', 'outcome', 'outcome_at', 'step_changed_at',
            'owner_id', 'internal_notes', 'perm_recording', 'perm_slides_share', 'perm_slides_adapt', 'permissions_at',
            'permissions_text_version', 'permissions_source', 'permission_withdrawn_at', 'publish_agreed_at', 'slides_path', 'slides_ext', 'slides_uploaded_at', 'mat_reading',
            'mat_questions', 'mat_activity', 'mat_reading_at', 'mat_questions_at', 'mat_activity_at', 'materials_changed_at', 'materials_sent_at', 'materials_accepted_at', 'created_at', 'updated_at',
        ], Schema::getColumnListing('lecture_proposals'));
        $this->assertEqualsCanonicalizing(['id', 'lecture_proposal_id', 'body', 'sent_by', 'created_at'], Schema::getColumnListing('proposal_feedback'));
        $this->assertTrue(Schema::hasColumn('teaching_units', 'lecture_proposal_id'));
        $this->assertTrue(Schema::hasColumn('series_lectures', 'proposal_id'));
        $this->assertTrue(Schema::hasColumn('series_lectures', 'public_proposal_id'));
        // No column for the token itself, and none for an address or a browser.
        foreach (Schema::getColumnListing('lecture_proposals') as $column) {
            $this->assertNotContains($column, ['token', 'ip', 'ip_address', 'user_agent', 'browser']);
        }
    }

    public function test_the_migration_goes_down_and_up_again(): void
    {
        $migration = require database_path('migrations/2026_12_17_100000_create_lecture_proposals_tables.php');

        try {
            $migration->down();
            $this->assertFalse(Schema::hasTable('lecture_proposals'));
            $this->assertFalse(Schema::hasTable('proposal_feedback'));
            $this->assertFalse(Schema::hasColumn('teaching_units', 'lecture_proposal_id'));
            $this->assertFalse(Schema::hasColumn('series_lectures', 'proposal_id'));
            $this->assertFalse(Schema::hasColumn('series_lectures', 'public_proposal_id'));
        } finally {
            if (Schema::hasTable('lecture_proposals')) {
                $migration->down();
            }
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('lecture_proposals'));
        $this->assertTrue(Schema::hasColumn('series_lectures', 'public_proposal_id'));
    }

    public function test_a_second_unit_linked_to_the_same_proposal_is_refused_by_the_database(): void
    {
        $proposal = LectureProposal::factory()->create();
        $this->unit($proposal->id, 'first');

        $this->expectException(QueryException::class);
        $this->unit($proposal->id, 'second');
    }

    public function test_units_without_a_proposal_may_be_many(): void
    {
        $this->unit(null, 'a');
        $this->unit(null, 'b');

        $this->assertSame(2, DB::table('teaching_units')->whereNull('lecture_proposal_id')->count());
    }

    public function test_two_lectures_cannot_hold_the_same_draft_proposal(): void
    {
        $proposal = LectureProposal::factory()->create();
        $series = LectureSeries::factory()->create();
        DB::table('series_lectures')->where('id', SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1])->id)->update(['proposal_id' => $proposal->id]);
        $second = SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2]);

        // The published copy may name the same proposal more than once; only the draft is unique.
        DB::table('series_lectures')->where('id', $second->id)->update(['public_proposal_id' => $proposal->id]);

        $this->expectException(QueryException::class);
        DB::table('series_lectures')->where('id', $second->id)->update(['proposal_id' => $proposal->id]);
    }

    public function test_deleting_a_proposal_clears_the_links_and_deletes_its_feedback(): void
    {
        $proposal = LectureProposal::factory()->create();
        ProposalFeedback::factory()->create(['lecture_proposal_id' => $proposal->id]);
        $unit = $this->unit($proposal->id, 'linked');
        $lecture = SeriesLecture::factory()->create();
        DB::table('series_lectures')->where('id', $lecture->id)->update(['proposal_id' => $proposal->id, 'public_proposal_id' => $proposal->id]);

        $proposal->delete();

        $this->assertSame(0, ProposalFeedback::count());
        $this->assertNull(DB::table('teaching_units')->where('id', $unit)->value('lecture_proposal_id'));
        $row = DB::table('series_lectures')->where('id', $lecture->id)->first();
        $this->assertNull($row->proposal_id);
        $this->assertNull($row->public_proposal_id);
    }

    public function test_deleting_a_series_or_a_user_keeps_the_proposal(): void
    {
        $series = LectureSeries::factory()->create();
        $user = User::factory()->create();
        $proposal = LectureProposal::factory()->create();
        $proposal->forceFill(['lecture_series_id' => $series->id, 'user_id' => $user->id, 'owner_id' => $user->id])->save();

        $series->delete();
        $user->delete();

        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->lecture_series_id);
        $this->assertNull($fresh->user_id);
        $this->assertNull($fresh->owner_id);
    }

    public function test_the_token_hash_and_internal_notes_are_hidden_from_array_output(): void
    {
        $proposal = LectureProposal::factory()->create(['title' => 'Shown']);
        $proposal->forceFill(['internal_notes' => 'Team only'])->save();
        $proposal = $proposal->fresh();

        $this->assertArrayNotHasKey('token_hash', $proposal->toArray());
        $this->assertArrayNotHasKey('internal_notes', $proposal->toArray());
        $this->assertStringNotContainsString($proposal->token_hash, $proposal->toJson());
        $this->assertStringNotContainsString('Team only', $proposal->toJson());
        $this->assertSame('Shown', $proposal->toArray()['title']);
    }

    public function test_nothing_can_be_mass_assigned(): void
    {
        $proposal = new LectureProposal;

        try {
            $proposal->fill(['title' => 'x', 'user_id' => 1, 'token_hash' => 'y']);
        } catch (MassAssignmentException) {
            // The application refuses a guarded field loudly.
        }

        $this->assertSame([], $proposal->getAttributes());
    }

    public function test_no_address_or_browser_detail_is_stored(): void
    {
        Mail::fake();
        // The test setup uses the array driver, which has no table: use the real one, as the server does.
        config(['session.driver' => 'database']);
        $ip = '203.0.113.77';
        $agent = 'InventedBrowser/9.9 (Test)';

        $this->withServerVariables(['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $agent])->post('/teaching/propose', [
            'title' => 'An invented lecture', 'description' => 'An invented description.', 'level' => 'Master', 'format' => 'Other',
            'name' => 'Ada Beispiel', 'email' => 'ada@example.test',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, LectureProposal::count());

        // proposal_feedback is left out: nothing writes to it in this request (its columns are checked above).
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (['lecture_proposals', 'teaching_log', 'sessions'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                // The session payload is stored base64-encoded: search the decoded text too.
                $text = json_encode($row).(isset($row->payload) ? base64_decode((string) $row->payload) : '');
                $this->assertStringNotContainsString($ip, $text, $table);
                $this->assertStringNotContainsString('InventedBrowser', $text, $table);
                $this->assertStringNotContainsString(bin2hex(substr((string) inet_pton($ip), 0, 4)), $text, $table);
            }
        }
    }
}
