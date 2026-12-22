<?php

namespace Tests\Feature\Conference;

use App\Conference\FinalDecision;
use App\Conference\FinalDecisionException;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** R5-10: the table `submission_decisions`, its model guards and the checks FinalDecision repeats inside the lock. */
class SubmissionDecisionModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
    }

    public function test_the_columns_exist_and_the_names_are_short(): void
    {
        $this->assertSame(
            ['id', 'submission_id', 'round', 'result', 'feedback', 'decided_by', 'saved_at', 'send_requested_at', 'sent_at', 'send_failures', 'created_at', 'updated_at', 'revisions_due_on', 'send_requested_by'],
            Schema::getColumnListing('submission_decisions'),
        );
        foreach (Schema::getIndexes('submission_decisions') as $index) {
            $this->assertLessThanOrEqual(64, strlen($index['name']), $index['name']);
        }
        foreach (Schema::getForeignKeys('submission_decisions') as $key) {
            $this->assertLessThanOrEqual(64, strlen((string) $key['name']), (string) $key['name']);
        }
        $unique = collect(Schema::getIndexes('submission_decisions'))->firstWhere('name', 'sub_decisions_submission_round_unique');
        $this->assertNotNull($unique);
        $this->assertSame(['submission_id', 'round'], $unique['columns']);
        $this->assertTrue($unique['unique']);
    }

    public function test_the_sending_columns_keys_and_index_are_there_with_short_names(): void
    {
        $index = collect(Schema::getIndexes('submission_decisions'))->firstWhere('name', 'sub_decisions_send_requested_index');
        $this->assertNotNull($index);
        $this->assertSame(['send_requested_at'], $index['columns']);
        $key = collect(Schema::getForeignKeys('submission_decisions'))->first(fn (array $key) => $key['columns'] === ['send_requested_by']);
        $this->assertNotNull($key);
        $this->assertSame('users', $key['foreign_table']);
        $this->assertSame('set null', $key['on_delete']);
        // SQLite does not keep the name of a key; the servers do.
        if ($key['name'] !== null) {
            $this->assertSame('sub_decisions_send_requested_by_fk', $key['name']);
        }
        foreach (Schema::getColumns('submission_decisions') as $column) {
            if (in_array($column['name'], ['revisions_due_on', 'send_requested_by'], true)) {
                $this->assertTrue($column['nullable'], $column['name']);
            }
        }
    }

    public function test_the_due_date_belongs_to_revisions_only(): void
    {
        $submission = Submission::factory()->create();
        foreach (['accept', 'reject'] as $result) {
            try {
                SubmissionDecision::factory()->result($result)->create(['submission_id' => $submission->id, 'revisions_due_on' => '2029-01-15']);
                $this->fail('A due date is for revisions only.');
            } catch (LogicException) {
                $this->assertSame(0, SubmissionDecision::count());
            }
        }
        $row = SubmissionDecision::factory()->result('revise')->create(['submission_id' => $submission->id, 'revisions_due_on' => '2029-01-15']);

        $this->assertSame('2029-01-15', $row->fresh()->revisions_due_on->format('Y-m-d'));
        $this->assertInstanceOf(CarbonImmutable::class, $row->fresh()->revisions_due_on);
    }

    public function test_a_member_who_pressed_send_all_and_leaves_keeps_the_row_with_an_empty_person(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $row = SubmissionDecision::factory()->create(['send_requested_at' => now(), 'send_requested_by' => $editor->id]);

        $this->assertSame($editor->id, $row->fresh()->sendRequestedBy->id);
        $editor->delete();

        $this->assertNull($row->fresh()->send_requested_by);
        $this->assertNotNull($row->fresh()->send_requested_at);
    }

    public function test_a_second_row_for_the_same_round_is_refused_by_the_database(): void
    {
        $submission = Submission::factory()->create();
        SubmissionDecision::factory()->create(['submission_id' => $submission->id]);
        SubmissionDecision::factory()->result('accept', 2)->create(['submission_id' => $submission->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        SubmissionDecision::factory()->create(['submission_id' => $submission->id]);
    }

    public function test_the_model_refuses_what_is_not_allowed(): void
    {
        $submission = Submission::factory()->create();
        $cases = [
            'unknown result' => ['result' => 'maybe'],
            'round 3' => ['round' => 3],
            'round 0' => ['round' => 0],
            'revise in round 2' => ['result' => 'revise', 'round' => 2],
            'no saved time' => ['saved_at' => null],
        ];
        foreach ($cases as $name => $attributes) {
            try {
                SubmissionDecision::factory()->create($attributes + ['submission_id' => $submission->id]);
                $this->fail($name.' must be refused.');
            } catch (LogicException) {
                $this->assertSame(0, SubmissionDecision::count(), $name);
            }
        }
    }

    public function test_nothing_is_fillable(): void
    {
        $this->expectException(MassAssignmentException::class);
        SubmissionDecision::query()->create(['submission_id' => 1, 'round' => 1, 'result' => 'accept']);
    }

    public function test_a_deleted_submission_deletes_its_decisions(): void
    {
        $submission = Submission::factory()->create();
        SubmissionDecision::factory()->create(['submission_id' => $submission->id]);

        $submission->delete();

        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_a_member_who_leaves_keeps_the_decision_with_an_empty_editor(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $row = SubmissionDecision::factory()->create(['decided_by' => $editor->id]);

        $editor->delete();

        $this->assertNull($row->fresh()->decided_by);
    }

    public function test_the_current_round_follows_the_status(): void
    {
        $rounds = [Submission::SUBMITTED => 1, Submission::REVISED => 2, Submission::REVISING => null, Submission::ACCEPTED => null, Submission::REJECTED => null];
        foreach ($rounds as $status => $round) {
            $this->assertSame($round, FinalDecision::currentRound(Submission::factory()->make(['status' => $status])), $status);
        }
    }

    public function test_the_checks_are_made_again_inside_the_lock(): void
    {
        $conference = Conference::factory()->upcoming()->create(['revisions_due_on' => '2029-01-15']);
        $submission = Submission::factory()->create(['conference_id' => $conference->id]);
        SubmissionReview::factory()->done()->create(['submission_id' => $submission->id]);
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $plain = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $own = User::factory()->withRoles(Role::FinalEditor)->create();
        $other = Submission::factory()->forUser($own)->create(['conference_id' => $conference->id]);
        SubmissionReview::factory()->done()->create(['submission_id' => $other->id]);
        $decisions = app(FinalDecision::class);
        $abort = function (callable $call, int $status): void {
            try {
                $call();
                $this->fail('Expected a refusal with '.$status);
            } catch (FinalDecisionException $e) {
                $this->assertSame($status, $e->abort);
            }
        };

        // A role that was taken away after the page was opened, the own submission and a declared conflict.
        $abort(fn () => $decisions->save($submission, $plain, 'accept', null), 403);
        $abort(fn () => $decisions->save($other, $own, 'accept', null), 403);
        $submission->forceFill(['editor_conflict' => true])->save();
        $abort(fn () => $decisions->save($submission->fresh(), $editor, 'accept', null), 403);
        $abort(fn () => $decisions->remove($submission->fresh(), $editor, 1), 403);
        $abort(fn () => $decisions->declareConflict($submission->fresh(), $plain), 403);
        $abort(fn () => $decisions->clearConflict($submission->fresh(), $editor), 403);
        $submission->forceFill(['editor_conflict' => false])->save();

        // A draft and a submission that is gone.
        $draft = Submission::factory()->draft()->create(['conference_id' => $conference->id]);
        $abort(fn () => $decisions->save($draft, $editor, 'accept', null), 404);
        $gone = Submission::factory()->create(['conference_id' => $conference->id]);
        $copy = $gone->replicate();
        $copy->id = $gone->id;
        $gone->delete();
        $abort(fn () => $decisions->save($copy, $editor, 'accept', null), 404);

        $this->assertSame(0, SubmissionDecision::count());
        $this->assertSame($editor->id, $decisions->save($submission->fresh(), $editor, 'accept', null)->decided_by);
    }
}
