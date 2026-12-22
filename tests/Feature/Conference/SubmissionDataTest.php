<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionWindow;
use App\Members\AnonymizeMember;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Submission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** R5-02: the table `submissions`, its keys and its model. */
class SubmissionDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
    }

    public function test_the_table_has_every_column_of_the_data_model_and_none_for_a_token_address_or_browser(): void
    {
        $columns = [
            'id', 'conference_id', 'user_id', 'token_hash', 'reference', 'status', 'title', 'format', 'strand', 'author_name', 'email',
            'affiliation', 'coauthors', 'sections', 'reference_list', 'keywords', 'unavailable_days', 'registration_promised',
            'coauthors_agreed', 'submitted_at', 'revised_at', 'before_revision', 'editor_conflict', 'conference_abstract_id', 'abstract_made_at', 'draft_saved_at',
            'created_at', 'updated_at',
        ];
        $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing('submissions'));
        foreach (Schema::getColumnListing('submissions') as $column) {
            $this->assertNotContains($column, ['token', 'ip', 'ip_address', 'user_agent', 'browser']);
        }
        $this->assertTrue(Schema::hasColumn('conferences', 'submissions_next_number'));
    }

    public function test_the_migration_goes_down_and_up_again(): void
    {
        $migration = require base_path('database/migrations/2027_01_16_100000_create_submissions_table.php');
        // R5-08 and R5-10: the reviews and the decisions point at the submissions, so they go first and come back last.
        $reviews = require base_path('database/migrations/2027_01_18_100000_create_submission_reviews_table.php');
        $decisions = require base_path('database/migrations/2027_01_19_100000_create_submission_decisions_table.php');
        // R5-11: the two columns and the index of sending go first and come back right after the table.
        $sending = require base_path('database/migrations/2027_01_20_100000_add_sending_to_submission_decisions.php');
        // R5-14: the column "an abstract was made once" goes first and comes back right after the table.
        $madeAt = require base_path('database/migrations/2027_01_21_100000_add_abstract_made_at_to_submissions.php');
        // R5-43: who declared a conflict points at the submissions too.
        $conflicts = require base_path('database/migrations/2027_02_02_100000_create_submission_editor_conflicts_table.php');

        try {
            $conflicts->down();
            $madeAt->down();
            $this->assertFalse(Schema::hasColumn('submissions', 'abstract_made_at'));
            $madeAt->up();
            $this->assertTrue(Schema::hasColumn('submissions', 'abstract_made_at'));
            $sending->down();
            $this->assertFalse(Schema::hasColumn('submission_decisions', 'revisions_due_on'));
            $this->assertFalse(Schema::hasColumn('submission_decisions', 'send_requested_by'));
            $this->assertNotContains('sub_decisions_send_requested_index', array_column(Schema::getIndexes('submission_decisions'), 'name'));
            $sending->up();
            $this->assertTrue(Schema::hasColumn('submission_decisions', 'revisions_due_on'));
            $sending->down();
            $decisions->down();
            $reviews->down();
            $migration->down();
            $this->assertFalse(Schema::hasTable('submissions'));
            $this->assertFalse(Schema::hasColumn('conferences', 'submissions_next_number'));
        } finally {
            if (Schema::hasTable('submission_decisions')) {
                $decisions->down();
            }
            if (Schema::hasTable('submission_reviews')) {
                $reviews->down();
            }
            if (Schema::hasTable('submissions')) {
                $migration->down();
            }
            $migration->up();
            $reviews->up();
            $decisions->up();
            $sending->up();
            $madeAt->up();
            $conflicts->up();
        }

        $this->assertTrue(Schema::hasTable('submissions'));
        $this->assertTrue(Schema::hasTable('submission_reviews'));
        $this->assertTrue(Schema::hasTable('submission_decisions'));
        $this->assertTrue(Schema::hasColumn('submission_decisions', 'send_requested_by'));
        $this->assertTrue(Schema::hasColumn('submissions', 'abstract_made_at'));
        $this->assertTrue(Schema::hasColumn('conferences', 'submissions_next_number'));
    }

    public function test_two_submissions_with_one_reference_in_a_conference_are_refused(): void
    {
        $conference = Conference::factory()->upcoming()->create();
        Submission::factory()->create(['conference_id' => $conference->id, 'reference' => 'EXCONF-001']);

        $this->expectException(QueryException::class);
        Submission::factory()->create(['conference_id' => $conference->id, 'reference' => 'EXCONF-001']);
    }

    public function test_many_drafts_without_a_reference_are_allowed(): void
    {
        $conference = Conference::factory()->upcoming()->create();

        Submission::factory()->count(3)->draft()->create(['conference_id' => $conference->id]);

        $this->assertSame(3, Submission::whereNull('reference')->count());
    }

    public function test_the_same_reference_in_two_conferences_is_allowed(): void
    {
        Submission::factory()->create(['reference' => 'SAME-001']);
        Submission::factory()->create(['reference' => 'SAME-001']);

        $this->assertSame(2, Submission::where('reference', 'SAME-001')->count());
    }

    public function test_a_reference_of_40_characters_fits(): void
    {
        $reference = str_repeat('N', 36).'-001';
        Submission::factory()->create(['reference' => $reference]);

        $this->assertSame($reference, Submission::first()->reference);
    }

    public function test_a_second_row_with_the_same_token_hash_is_refused(): void
    {
        $hash = hash('sha256', 'invented');
        Submission::factory()->create(['token_hash' => $hash]);

        $this->expectException(QueryException::class);
        Submission::factory()->create(['token_hash' => $hash]);
    }

    public function test_a_conference_with_submissions_cannot_be_deleted(): void
    {
        $submission = Submission::factory()->create();

        try {
            $submission->conference->delete();
            $this->fail('The conference was deleted.');
        } catch (QueryException) {
            $this->assertDatabaseHas('submissions', ['id' => $submission->id]);
        }
    }

    public function test_deleting_a_user_or_an_abstract_empties_the_link_and_keeps_the_row(): void
    {
        $user = User::factory()->create();
        $abstract = ConferenceAbstract::factory()->create();
        $submission = Submission::factory()->forUser($user)->create();
        $submission->forceFill(['conference_abstract_id' => $abstract->id])->save();

        $user->delete();
        $abstract->delete();

        $fresh = $submission->fresh();
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->user_id);
        $this->assertNull($fresh->conference_abstract_id);
    }

    public function test_one_abstract_belongs_to_one_submission_only(): void
    {
        $abstract = ConferenceAbstract::factory()->create();
        Submission::factory()->create(['conference_abstract_id' => $abstract->id]);

        $this->expectException(QueryException::class);
        Submission::factory()->create(['conference_abstract_id' => $abstract->id]);
    }

    public function test_nothing_is_mass_assignable(): void
    {
        foreach (['title', 'email', 'token_hash', 'user_id', 'status', 'reference'] as $field) {
            try {
                new Submission([$field => 'x']);
                $this->fail($field.' was mass assignable.');
            } catch (MassAssignmentException) {
                $this->assertTrue(true);
            }
        }
        $this->assertEmpty((new Submission)->getFillable());
    }

    public function test_token_hash_email_and_first_version_are_hidden_from_array_and_json(): void
    {
        $submission = Submission::factory()->create(['before_revision' => ['title' => 'First']]);

        foreach ([$submission->toArray(), json_decode($submission->toJson(), true)] as $array) {
            $this->assertArrayNotHasKey('token_hash', $array);
            $this->assertArrayNotHasKey('email', $array);
            $this->assertArrayNotHasKey('before_revision', $array);
            $this->assertArrayHasKey('title', $array);
        }
    }

    public function test_the_email_is_stored_in_lower_case(): void
    {
        $submission = Submission::factory()->create(['email' => '  First.Last@Example.ORG ']);

        $this->assertSame('first.last@example.org', $submission->email);
        $this->assertSame('first.last@example.org', DB::table('submissions')->value('email'));
    }

    public function test_an_unknown_status_or_format_is_refused_by_the_model(): void
    {
        $submission = Submission::factory()->create();

        foreach ([['status', 'sent'], ['format', 'keynote']] as [$field, $value]) {
            try {
                $submission->forceFill([$field => $value])->save();
                $this->fail($field.' '.$value.' was saved.');
            } catch (LogicException) {
                $submission->refresh();
            }
        }
        $submission->forceFill(['format' => null])->save();
        foreach (Submission::STATUSES as $status) {
            $submission->forceFill(['status' => $status])->save();
        }
        $this->assertSame(['draft', 'submitted', 'revising', 'revised', 'accepted', 'rejected'], Submission::STATUSES);
    }

    public function test_a_new_row_is_a_draft_with_no_sections(): void
    {
        $submission = new Submission;
        $submission->forceFill(['conference_id' => Conference::factory()->upcoming()->create()->id, 'token_hash' => hash('sha256', 'x'), 'email' => 'a@example.org'])->save();

        $fresh = $submission->fresh();
        $this->assertTrue($fresh->isDraft());
        $this->assertSame([], $fresh->sections);
        $this->assertNull($fresh->author_name);
        $this->assertFalse($fresh->registration_promised);
        $this->assertFalse($fresh->editor_conflict);
    }

    public function test_sections_read_back_as_heading_then_text(): void
    {
        $submission = Submission::factory()->create();

        $rows = $submission->fresh()->sections;
        $this->assertCount(6, $rows);
        $this->assertSame(SubmissionWindow::HEADINGS, array_column($rows, 'heading'));
        foreach ($rows as $row) {
            $this->assertSame(['heading', 'text'], array_keys($row));
        }
        $this->assertStringContainsString('Methods', $submission->fresh()->sectionText('Methods'));
        $this->assertSame('', $submission->fresh()->sectionText('Nothing'));
    }

    public function test_the_first_version_reads_back_in_the_fixed_key_order(): void
    {
        $submission = Submission::factory()->create(['before_revision' => [
            'keywords' => 'a, b, c',
            'sections' => [['text' => 'Second text', 'heading' => 'Purpose'], ['text' => 'First text', 'heading' => 'Introduction']],
            'title' => 'The first title',
            'reference_list' => null,
        ]]);

        $first = $submission->fresh()->firstVersion();
        // R5-12 added the parts the author may change in the revision. A snapshot from before holds none of them.
        $this->assertSame(['title', 'sections', 'reference_list', 'keywords', 'format', 'strand', 'affiliation', 'coauthors', 'unavailable_days', 'extended'], array_keys($first));
        $this->assertFalse($first['extended']);
        $this->assertNull($first['format']);
        $this->assertNull($first['unavailable_days']);
        $this->assertSame([['heading' => 'Introduction', 'text' => 'First text'], ['heading' => 'Purpose', 'text' => 'Second text']], $first['sections']);
        $this->assertSame('The first title', $first['title']);
        $this->assertNull(Submission::factory()->create()->firstVersion());
    }

    public function test_times_read_back_as_immutable_dates(): void
    {
        $submission = Submission::factory()->create(['submitted_at' => '2028-11-30 10:00:00']);

        $this->assertInstanceOf(CarbonImmutable::class, $submission->fresh()->submitted_at);
        $this->assertSame('2028-11-30 10:00:00', $submission->fresh()->submitted_at->format('Y-m-d H:i:s'));
    }

    public function test_ending_a_membership_empties_user_id_and_keeps_the_row(): void
    {
        $this->assertSame('unlink', AnonymizeMember::REFERENCES['submissions.user_id']);
        $user = User::factory()->create();
        $submission = Submission::factory()->forUser($user)->create();
        $before = $submission->fresh();
        $other = Submission::factory()->forUser(User::factory()->create())->create();

        $this->travelTo('2028-12-02 12:00:00');
        app(AnonymizeMember::class)($user, now());

        $after = $submission->fresh();
        $this->assertNull($after->user_id);
        $this->assertSame($before->author_name, $after->author_name);
        $this->assertSame($before->email, $after->email);
        $this->assertSame($before->token_hash, $after->token_hash);
        $this->assertEquals($before->updated_at, $after->updated_at);
        $this->assertNotNull($other->fresh()->user_id);
    }
}
