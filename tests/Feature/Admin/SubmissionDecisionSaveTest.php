<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: saving the decision of round 1 and round 2. Time is pinned. Saving sends nothing and changes no status. */
class SubmissionDecisionSaveTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
    }

    /** @return array<string, array{string}> */
    public static function whoDecides(): array
    {
        return ['final editor' => ['editor'], 'admin' => ['admin']];
    }

    #[DataProvider('whoDecides')]
    public function test_a_decision_is_saved_by_the_final_editor_and_by_an_admin(string $who): void
    {
        $this->finished();
        $by = $this->{$who};

        $this->save($by, ['result' => 'revise', 'feedback' => "First line\r\n\r\nSecond line  "])
            ->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors()->assertSessionHas('status', 'Decision saved. It is not sent yet.');

        $row = SubmissionDecision::sole();
        $this->assertSame($this->submission->id, $row->submission_id);
        $this->assertSame(1, $row->round);
        $this->assertSame('revise', $row->result);
        $this->assertSame("First line\n\nSecond line", $row->feedback);
        $this->assertSame($by->id, $row->decided_by);
        $this->assertSame('2028-12-01 12:00:00', $row->saved_at->format('Y-m-d H:i:s'));
        $this->assertNull($row->sent_at);
        $this->assertNull($row->send_requested_at);
        $this->assertSame(0, $row->send_failures);
    }

    public function test_one_log_line_with_ids_only_and_nothing_sent_and_the_status_unchanged(): void
    {
        $this->finished();

        $this->save($this->editor, ['result' => 'accept', 'feedback' => 'Secret Quokka feedback.'])->assertSessionHasNoErrors();

        $line = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_SUBMISSION, 'decided', $this->editor->id, $this->submission->id], [$line->kind, $line->action, $line->actor_id, $line->item_id]);
        $this->assertSame('Saved the final decision of submission '.$this->submission->id, LogLines::describe('content', $line));
        $this->assertStringNotContainsString('Quokka', json_encode($line->getAttributes()));
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
        Mail::assertNothingOutgoing();
        Mail::assertNothingQueued();
    }

    public function test_the_feedback_is_optional_for_acceptance_and_rejection(): void
    {
        $this->finished();
        $this->save($this->editor, ['result' => 'reject', 'feedback' => ''])->assertSessionHasNoErrors();

        $this->assertNull(SubmissionDecision::sole()->feedback);
    }

    public function test_it_is_refused_without_a_finished_review(): void
    {
        $text = 'At least one review must be finished before you decide.';
        $refused = fn () => $this->save()->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['decision' => $text]);

        // Nothing at all; an open review; a handed-back one; an open one whose reviewer left.
        $refused();
        $this->openReview();
        $refused();
        SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submission->id, 'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id]);
        $refused();
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => null]);
        $refused();

        $this->assertSame(0, SubmissionDecision::count());
        $this->assertSame(0, ContentLog::count());
        $html = $this->page();
        $this->assertStringContainsString('0 of 1 assigned reviews are finished. The decision can be saved once at least one review is finished.', $html);
        $this->assertStringNotContainsString('Save the decision', $html);
        $this->assertStringContainsString('Not decided.', $html);
    }

    public function test_it_is_allowed_with_one_finished_and_one_open_review_and_the_page_counts(): void
    {
        $this->finished();
        $this->openReview();

        $html = $this->page();
        $this->assertStringContainsString('1 of 2 assigned reviews are finished.', $html);
        $this->assertStringContainsString('Save the decision', $html);

        $this->save()->assertSessionHasNoErrors();
        $this->assertSame(1, SubmissionDecision::count());
    }

    public function test_the_finished_review_of_a_reviewer_who_left_counts(): void
    {
        $row = $this->finished();
        $row->forceFill(['reviewer_id' => null])->save();

        $this->save()->assertSessionHasNoErrors();
        $this->assertSame(1, SubmissionDecision::count());
    }

    public function test_the_result_must_be_one_of_the_choices(): void
    {
        $this->finished();

        foreach ([['result' => ''], ['result' => 'maybe'], ['result' => ['accept']]] as $data) {
            $this->save($this->editor, $data)->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['result' => 'Please choose the final decision.']);
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_the_form_keeps_what_was_typed_after_a_refusal(): void
    {
        $this->finished();

        $html = $this->actingAs($this->editor)->followingRedirects()
            ->put($this->base().'/decision', ['do' => 'save', 'result' => '', 'feedback' => 'Typed Quokka words'])->assertOk()->getContent();

        $this->assertStringContainsString('Typed Quokka words', $html);
        $this->assertStringContainsString('Please choose the final decision.', $html);
    }

    public function test_the_feedback_is_limited_to_4000_characters_with_line_breaks_counted_once(): void
    {
        $this->finished();
        $ok = str_repeat("abc\r\n", 999).'abcd';

        $this->save($this->editor, ['feedback' => $ok])->assertSessionHasNoErrors();
        $row = SubmissionDecision::sole();
        $this->assertSame(4000, mb_strlen((string) $row->feedback));
        $this->assertStringNotContainsString("\r", (string) $row->feedback);

        $row->delete();
        $this->save($this->editor, ['feedback' => $ok.'e'])->assertSessionHasErrors(['feedback' => 'This is too long. Use at most 4,000 characters.']);
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_feedback_is_needed_for_revisions_only(): void
    {
        $this->finished();

        $this->save($this->editor, ['result' => 'revise', 'feedback' => '  '])->assertSessionHasErrors(['feedback' => 'Please write what the authors should change.']);
        $this->assertSame(0, SubmissionDecision::count());
        $this->save($this->editor, ['result' => 'revise', 'feedback' => 'Add the numbers.'])->assertSessionHasNoErrors();
        $this->assertSame(1, SubmissionDecision::count());
    }

    public function test_revisions_need_a_date_that_is_not_in_the_past_in_the_conference_zone(): void
    {
        $this->finished();
        $text = 'Set the date for revised abstracts in the conference first.';

        $this->conference->forceFill(['revisions_due_on' => null])->save();
        $this->save($this->editor, ['result' => 'revise'])->assertSessionHasErrors(['decision' => $text]);
        // Pinned at 12:00 UTC on 1 December: it is still 1 December in Berlin, so today is allowed and yesterday is not.
        $this->conference->forceFill(['revisions_due_on' => '2028-11-30'])->save();
        $this->save($this->editor, ['result' => 'revise'])->assertSessionHasErrors(['decision' => $text]);
        $this->assertSame(0, SubmissionDecision::count());

        $this->conference->forceFill(['revisions_due_on' => '2028-12-01'])->save();
        $this->save($this->editor, ['result' => 'revise'])->assertSessionHasNoErrors();
        $this->assertSame(1, SubmissionDecision::count());
    }

    public function test_the_due_date_is_read_in_the_conference_zone_late_in_the_evening(): void
    {
        $this->finished();
        // 23:30 UTC on 1 December is already 2 December in Berlin.
        $this->travelTo('2028-12-01 23:30:00');
        $this->conference->forceFill(['revisions_due_on' => '2028-12-01'])->save();

        $this->save($this->editor, ['result' => 'revise'])->assertSessionHasErrors(['decision' => 'Set the date for revised abstracts in the conference first.']);
    }

    public function test_a_second_save_is_refused_and_the_row_is_unchanged(): void
    {
        $this->finished();
        $this->save($this->editor, ['result' => 'accept', 'feedback' => 'First note.'])->assertSessionHasNoErrors();

        $this->save($this->admin, ['result' => 'reject', 'feedback' => 'Second note.'])
            ->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['decision' => 'A decision is already saved. Change it first.']);

        $row = SubmissionDecision::sole();
        $this->assertSame(['accept', 'First note.', $this->editor->id], [$row->result, $row->feedback, $row->decided_by]);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_round_two_for_a_revised_submission_needs_no_new_review_and_refuses_revisions(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISED])->save();
        SubmissionDecision::factory()->result('revise')->sent()->create(['submission_id' => $this->submission->id]);

        $html = $this->page();
        $this->assertStringNotContainsString('assigned reviews are finished', $html);
        $this->assertStringContainsString('Save the decision', $html);
        $this->assertStringNotContainsString('Acceptance subject to revisions</option>', $html);

        $this->save($this->editor, ['result' => 'revise', 'feedback' => 'Again.'])->assertSessionHasErrors(['result' => 'Please choose the final decision.']);
        $this->save($this->editor, ['result' => 'accept'])->assertSessionHasNoErrors();

        $this->assertSame([1, 2], SubmissionDecision::orderBy('round')->pluck('round')->all());
        $this->assertSame('accept', SubmissionDecision::where('round', 2)->sole()->result);
        $this->assertSame(Submission::REVISED, $this->submission->fresh()->status);
    }

    public function test_it_is_refused_when_nothing_is_left_to_decide(): void
    {
        $this->finished();
        foreach ([Submission::REVISING, Submission::ACCEPTED, Submission::REJECTED] as $status) {
            $this->submission->forceFill(['status' => $status])->save();
            $this->save()->assertSessionHasErrors(['decision' => 'There is nothing left to decide for this submission.']);
            $this->assertStringNotContainsString('Save the decision', $this->page());
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_the_page_before_any_review_and_the_page_of_a_submission_without_a_round_say_not_decided(): void
    {
        $this->assertStringContainsString('Not decided.', $this->page());
        $this->submission->forceFill(['status' => Submission::ACCEPTED])->save();
        $html = $this->page();
        $this->assertStringContainsString('Not decided.', $html);
        $this->assertStringNotContainsString('assigned reviews are finished', $html);
    }

    public function test_feedback_name_and_title_with_script_show_as_text(): void
    {
        $this->finished();
        $this->submission->forceFill(['author_name' => 'Mallory <script>alert(2)</script>'])->save();
        $this->save($this->editor, ['feedback' => 'Feedback <script>alert(3)</script> end'])->assertSessionHasNoErrors();

        $html = $this->page();

        $this->assertStringContainsString('Feedback &lt;script&gt;alert(3)&lt;/script&gt; end', $html);
        $this->assertStringContainsString('To:</strong> Mallory &lt;script&gt;alert(2)&lt;/script&gt;, corresponding author', $html);
        foreach (['alert(1)', 'alert(2)', 'alert(3)'] as $call) {
            $this->assertStringNotContainsString('<script>'.$call, $html);
        }
    }

    public function test_the_saved_state_shows_who_and_when_and_hides_the_form(): void
    {
        $this->finished();
        $this->save($this->editor, ['feedback' => "Line one\n\nLine two"])->assertSessionHasNoErrors();

        $html = $this->page();

        $this->assertStringContainsString('Decision: Acceptance', $html);
        $this->assertStringContainsString('saved, not sent yet', $html);
        $this->assertStringContainsString('Saved by Edda Editorial on 1 December 2028, 13:00 (Berlin time)', $html);
        $this->assertStringContainsString('Line one', $html);
        $this->assertStringContainsString('Change the decision', $html);
        $this->assertStringNotContainsString('Save the decision', $html);
        // R5-11: the button now exists, next to "Change the decision".
        $this->assertStringContainsString('Send to the author', $html);
    }

    public function test_without_feedback_the_page_says_so(): void
    {
        $this->finished();
        $this->save($this->editor, ['result' => 'reject', 'feedback' => ''])->assertSessionHasNoErrors();

        $this->assertStringContainsString('No feedback.', $this->page());
    }

    public function test_a_second_decision_for_the_same_round_cannot_be_inserted(): void
    {
        SubmissionDecision::factory()->create(['submission_id' => $this->submission->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        SubmissionDecision::factory()->create(['submission_id' => $this->submission->id]);
    }
}
