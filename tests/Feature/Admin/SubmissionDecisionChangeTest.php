<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\FinalDecision;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: "Change the decision": allowed before sending, refused after. Time is pinned. */
class SubmissionDecisionChangeTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
        $this->finished();
    }

    private function change(?User $by = null, ?int $seen = null)
    {
        return $this->actingAs($by ?? $this->editor)->delete($this->base().'/decision', ['decision' => $seen ?? SubmissionDecision::query()->latest('id')->value('id')]);
    }

    public function test_change_before_sending_deletes_the_row_writes_a_line_and_refills_the_form(): void
    {
        $this->save($this->editor, ['result' => 'revise', 'feedback' => 'Keep Quokka text.'])->assertSessionHasNoErrors();

        $html = $this->actingAs($this->editor)->followingRedirects()->delete($this->base().'/decision', ['decision' => SubmissionDecision::sole()->id])->assertOk()->getContent();

        $this->assertSame(0, SubmissionDecision::count());
        $this->assertStringContainsString('Keep Quokka text.', $html);
        $this->assertMatchesRegularExpression('/<option value="revise"\s+selected>/', $html);
        $this->assertStringContainsString('Save the decision', $html);
        $this->assertStringContainsString('The decision is removed. You can change it now.', $html);
        $lines = ContentLog::orderBy('id')->get();
        $this->assertSame(['decided', 'decision_removed'], $lines->pluck('action')->all());
        $this->assertSame([$this->editor->id, $this->submission->id], [$lines[1]->actor_id, $lines[1]->item_id]);
        $this->assertStringContainsString('Removed the saved decision of submission '.$this->submission->id, LogLines::describe('content', $lines[1]));
    }

    public function test_a_changed_decision_can_be_saved_again(): void
    {
        $this->save($this->editor, ['result' => 'accept'])->assertSessionHasNoErrors();
        $this->change()->assertSessionHasNoErrors();

        $this->save($this->admin, ['result' => 'reject'])->assertSessionHasNoErrors();

        $this->assertSame('reject', SubmissionDecision::sole()->result);
    }

    public function test_a_sent_decision_is_refused_and_kept(): void
    {
        $this->submission->forceFill(['status' => Submission::ACCEPTED])->save();
        $row = SubmissionDecision::factory()->sent()->create(['submission_id' => $this->submission->id, 'decided_by' => $this->editor->id]);

        $this->change()->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['decision' => 'The decision was sent. It can no longer be changed.']);
        $this->change($this->admin)->assertSessionHasErrors(['decision' => 'The decision was sent. It can no longer be changed.']);

        $this->assertNotNull($row->fresh());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_sent_round_one_row_does_not_block_nothing_to_change_in_round_two(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISED])->save();
        SubmissionDecision::factory()->result('revise')->sent()->create(['submission_id' => $this->submission->id]);

        $this->change()->assertSessionHasErrors(['decision' => 'There is no saved decision to change.']);
        $this->assertSame(1, SubmissionDecision::count());
    }

    public function test_nothing_to_change(): void
    {
        $this->change()->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['decision' => 'There is no saved decision to change.']);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_model_guards_a_sent_row(): void
    {
        $row = SubmissionDecision::factory()->sent()->create(['submission_id' => $this->submission->id]);

        try {
            $row->forceFill(['feedback' => 'Changed'])->save();
            $this->fail('A sent decision must not change.');
        } catch (LogicException) {
            $this->assertSame('An invented note from the editor.', $row->fresh()->feedback);
        }
        try {
            $row->delete();
            $this->fail('A sent decision must not be deleted.');
        } catch (LogicException) {
            $this->assertNotNull($row->fresh());
        }
        // The delete of the whole submission cascades in the database and is not affected.
        $this->submission->delete();
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_after_the_change_a_reviewer_can_save_again(): void
    {
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $reviewer->id]);
        $this->save($this->editor)->assertSessionHasNoErrors();
        $this->actingAs($reviewer)->put('/admin/conference/reviews/'.$row->id, ['recommendation' => 'accept', 'comments' => 'Too late.'])
            ->assertSessionHasErrors(['review' => 'The final editor has decided. Your review can no longer be changed.']);
        $this->assertSame('open', $row->fresh()->status);

        $this->change()->assertSessionHasNoErrors();
        $this->actingAs($reviewer)->put('/admin/conference/reviews/'.$row->id, ['recommendation' => 'accept', 'comments' => 'In time.'])->assertSessionHasNoErrors();

        $this->assertSame('done', $row->fresh()->status);
    }

    public function test_an_old_page_cannot_remove_a_newer_decision(): void
    {
        $this->save($this->editor, ['result' => 'accept'])->assertSessionHasNoErrors();
        $old = SubmissionDecision::sole()->id;
        $this->change()->assertSessionHasNoErrors();
        // SQLite may give the freed number again; on the server it does not.
        $new = SubmissionDecision::factory()->create(['id' => $old + 7, 'submission_id' => $this->submission->id, 'decided_by' => $this->admin->id]);

        foreach ([$old, 0, -1] as $seen) {
            $this->change($this->editor, $seen)->assertSessionHasErrors(['decision' => FinalDecision::CHANGED]);
        }
        $this->actingAs($this->editor)->delete($this->base().'/decision')->assertSessionHasErrors(['decision' => FinalDecision::CHANGED]);
        $this->actingAs($this->editor)->delete($this->base().'/decision', ['decision' => ['x']])->assertSessionHasErrors(['decision' => FinalDecision::CHANGED]);

        $this->assertNotNull($new->fresh());
    }
}
