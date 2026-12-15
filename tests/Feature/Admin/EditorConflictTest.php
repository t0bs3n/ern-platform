<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Models\ContentLog;
use App\Models\SubmissionDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: "I cannot decide this: conflict of interest" and "Let the final editor decide again". Time is pinned. */
class EditorConflictTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
        $this->finished();
    }

    private function declare()
    {
        return $this->actingAs($this->editor)->post($this->base().'/editor-conflict');
    }

    public function test_declare_sets_the_flag_writes_a_line_and_the_page_says_an_admin_decides(): void
    {
        $this->assertStringContainsString('I cannot decide this: conflict of interest', $this->page($this->editor));

        $this->declare()->assertRedirect($this->base().'#decision')->assertSessionHas('status', 'An admin decides this submission now.');

        $this->assertTrue($this->submission->fresh()->editor_conflict);
        $line = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_SUBMISSION, 'editor_conflict', $this->editor->id, $this->submission->id], [$line->kind, $line->action, $line->actor_id, $line->item_id]);
        $this->assertStringContainsString('conflict of interest', LogLines::describe('content', $line));
        $editorPage = $this->page($this->editor);
        $this->assertStringContainsString('Decided by an admin.', $editorPage);
        $this->assertStringNotContainsString('Save the decision', $editorPage);
        $this->assertStringNotContainsString('Let the final editor decide again', $editorPage);
        $adminPage = $this->page($this->admin);
        $this->assertStringContainsString('Decided by an admin.', $adminPage);
        $this->assertStringContainsString('Save the decision', $adminPage);
        $this->assertStringContainsString('Let the final editor decide again', $adminPage);
    }

    public function test_the_table_shows_decided_by_an_admin(): void
    {
        $this->declare();

        $html = $this->actingAs($this->admin)->get('/admin/conference/ernc28/submissions')->assertOk()->getContent();

        $this->assertStringContainsString('Decided by an admin', $html);
    }

    public function test_it_is_refused_while_a_decision_is_saved(): void
    {
        $this->save()->assertSessionHasNoErrors();

        $this->declare()->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['decision' => 'Change the decision first. Then hand it to an admin.']);

        $this->assertFalse($this->submission->fresh()->editor_conflict);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_pressed_twice_changes_nothing_and_answers_the_same(): void
    {
        $this->declare()->assertSessionHas('status', 'An admin decides this submission now.');
        $this->declare()->assertSessionHas('status', 'An admin decides this submission now.')->assertSessionHasNoErrors();

        $this->assertSame(1, ContentLog::count());
        $this->assertTrue($this->submission->fresh()->editor_conflict);
    }

    public function test_an_admin_decides_then_clears_and_the_final_editor_decides_again(): void
    {
        $this->declare();
        $this->save($this->editor)->assertForbidden();

        $this->actingAs($this->admin)->delete($this->base().'/editor-conflict')->assertRedirect($this->base().'#decision')->assertSessionHas('status', 'The final editor can decide again.');

        $this->assertFalse($this->submission->fresh()->editor_conflict);
        $this->assertSame(['editor_conflict', 'editor_cleared'], ContentLog::orderBy('id')->pluck('action')->all());
        $this->assertStringContainsString('Let the final editor decide', LogLines::describe('content', ContentLog::orderByDesc('id')->first()));
        $this->save($this->editor)->assertSessionHasNoErrors();
        $this->assertSame($this->editor->id, SubmissionDecision::sole()->decided_by);
    }

    public function test_clearing_when_nothing_is_declared_changes_nothing(): void
    {
        $this->actingAs($this->admin)->delete($this->base().'/editor-conflict')->assertSessionHasNoErrors();

        $this->assertSame(0, ContentLog::count());
    }

    public function test_it_is_refused_when_nothing_is_left_to_decide(): void
    {
        $this->submission->forceFill(['status' => 'accepted'])->save();

        $this->declare()->assertSessionHasErrors(['decision' => 'There is nothing left to decide for this submission.']);

        $this->assertFalse($this->submission->fresh()->editor_conflict);
    }

    public function test_the_action_words_fit_the_log_column(): void
    {
        foreach ([ContentLog::DECIDED, ContentLog::DECISION_REMOVED, ContentLog::EDITOR_CONFLICT, ContentLog::EDITOR_CLEARED] as $word) {
            $this->assertLessThanOrEqual(20, strlen($word));
        }
    }
}
