<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\DecisionSender;
use App\Conference\FinalDecision;
use App\Conference\FinalDecisionException;
use App\Conference\OwnReview;
use App\Conference\ReviewerAssignmentException;
use App\Conference\SubmissionAttention;
use App\Conference\SubmissionConflicts;
use App\Conference\SubmissionContact;
use App\Conference\SubmissionContactRefused;
use App\Conference\SubmissionDeleter;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\ContentLog;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        $this->declare()->assertRedirect('/admin/conference/ernc28/submissions')->assertSessionHas('status', 'An admin decides this submission now. You no longer see it.');

        $this->assertTrue($this->submission->fresh()->editor_conflict);
        $line = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_SUBMISSION, 'editor_conflict', $this->editor->id, $this->submission->id], [$line->kind, $line->action, $line->actor_id, $line->item_id]);
        $this->assertStringContainsString('conflict of interest', LogLines::describe('content', $line));
        $this->actingAs($this->editor)->get($this->base())->assertForbidden();
        $adminPage = $this->page($this->admin);
        $this->assertStringContainsString('Decided by an admin.', $adminPage);
        $this->assertStringContainsString('Save the decision', $adminPage);
        $this->assertStringContainsString('Let the final editor decide again', $adminPage);
    }

    /** R5-43: the platform was told about the conflict, so nothing of the submission is shown to this person any more. */
    public function test_the_person_who_declared_sees_only_the_number(): void
    {
        $this->declare();
        $this->save($this->admin)->assertSessionHasNoErrors();
        $list = '/admin/conference/ernc28/submissions';

        $html = $this->actingAs($this->editor)->get($list)->assertOk()->assertSee('You declared a conflict of interest')->assertSee($this->submission->reference)->getContent();
        $this->assertStringNotContainsString(e($this->submission->title), $html);
        $this->assertStringNotContainsString($this->submission->author_name, $html);
        $this->actingAs($this->editor)->get($list.'?q='.urlencode($this->submission->title))->assertOk()->assertDontSee('You declared a conflict of interest');
        $this->actingAs($this->admin)->get($list)->assertSee($this->submission->title);
    }

    /** R5-43: the conflict belongs to the person. Giving the role away opens nothing. */
    public function test_giving_the_role_away_does_not_open_the_decision(): void
    {
        $this->editor = User::factory()->withRoles(Role::FinalEditor, Role::Admin)->create();
        $this->declare();
        $this->editor->roles()->where('role', Role::FinalEditor->value)->delete();
        $this->editor->refresh()->unsetRelation('roles');

        $this->actingAs($this->editor)->get($this->base())->assertForbidden();
        $this->save($this->editor)->assertForbidden();
        $this->actingAs($this->editor)->delete($this->base().'/editor-conflict')->assertForbidden();
        try {
            app(FinalDecision::class)->save($this->submission, $this->editor, SubmissionDecision::ACCEPT, null);
            $this->fail('The check under the lock must refuse too.');
        } catch (FinalDecisionException $e) {
            $this->assertSame(403, $e->abort);
        }

        // Also after an admin gave the decision to the new final editor.
        $this->actingAs($this->admin)->delete($this->base().'/editor-conflict')->assertSessionHasNoErrors();
        $this->actingAs($this->editor)->get($this->base())->assertForbidden();
        $this->save($this->editor)->assertForbidden();
        $this->assertSame(0, SubmissionDecision::count());
        $this->save($this->admin)->assertSessionHasNoErrors();
        $this->assertSame(0, DecisionSender::eligibleIn([$this->submission->conference_id], $this->editor)->count());
        $this->assertSame(1, DecisionSender::eligibleIn([$this->submission->conference_id], $this->admin)->count());
    }

    public function test_a_person_who_declared_is_not_offered_as_a_reviewer(): void
    {
        $this->editor->roles()->create(['role' => Role::Reviewer]);
        $pool = fn () => SubmissionConflicts::reviewerPool($this->submission)->pluck('users.id')->all();
        $this->assertContains($this->editor->id, $pool());

        $this->declare();

        $this->assertNotContains($this->editor->id, $pool());
    }

    public function test_an_own_open_review_is_closed_to_the_person_who_declared(): void
    {
        $this->editor->giveRole(Role::Reviewer);
        $review = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->editor->id]);
        $this->editor->refresh();
        $this->actingAs($this->editor)->get('/admin/conference/reviews/'.$review->id)->assertOk();

        $this->declare();

        // Handed back with it: the place is free, and the row is closed to this person.
        $this->assertSame(SubmissionReview::CONFLICT, $review->fresh()->status);
        $this->actingAs($this->editor)->get('/admin/conference/reviews/'.$review->id)->assertNotFound();
    }

    public function test_a_finished_review_of_the_person_stays_and_is_closed_to_them(): void
    {
        $this->editor->giveRole(Role::Reviewer);
        $review = SubmissionReview::factory()->done('accept')->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->editor->id]);
        $this->editor->refresh();

        $this->declare();

        $this->assertSame(SubmissionReview::DONE, $review->fresh()->status);
        $this->actingAs($this->editor)->get('/admin/conference/reviews')->assertOk()->assertSee('You declared a conflict of interest')->assertDontSee($this->submission->title);
        $this->actingAs($this->editor)->get('/admin/conference/reviews/'.$review->id)->assertForbidden();
        $this->expectException(ReviewerAssignmentException::class);
        app(OwnReview::class)->save($review->fresh(), $this->editor, 'reject', 'Changed.');
    }

    /** R5-43: every other place, for a person who declared, is an admin and no longer holds the final editor role. */
    public function test_nothing_else_opens_for_an_admin_who_declared_and_gave_the_role_away(): void
    {
        $person = User::factory()->withRoles(Role::FinalEditor, Role::Admin)->create();
        $this->actingAs($person)->post($this->base().'/editor-conflict')->assertRedirect();
        $person->roles()->where('role', Role::FinalEditor->value)->delete();
        $person->refresh()->unsetRelation('roles');
        $lines = fn (User $user) => implode("\n", array_column(app(SubmissionAttention::class)->lines($user), 'text'));
        $logged = 'Handed the decision of submission '.$this->submission->id;

        $this->assertStringContainsString('for a decision', $lines($this->admin));
        $this->assertStringNotContainsString('for a decision', $lines($person));
        $this->actingAs($this->admin)->get('/admin/system/logs/content')->assertOk()->assertSee($logged);
        $this->actingAs($person)->get('/admin/system/logs/content')->assertOk()->assertDontSee($logged);
        $this->actingAs($person)->put($this->base().'/contact', [])->assertForbidden();
        $this->actingAs($person)->post($this->base().'/link')->assertForbidden();

        // The checks under the lock, without the policy in front.
        try {
            SubmissionContact::renewLink($this->submission, $person);
            $this->fail('A new link must be refused.');
        } catch (SubmissionContactRefused) {
        }
        try {
            SubmissionDeleter::delete($this->submission, $person);
            $this->fail('Deleting must be refused.');
        } catch (SubmissionContactRefused) {
        }
        $this->assertNotNull($this->submission->fresh());

        $this->save($this->admin)->assertSessionHasNoErrors();
        SubmissionDecision::query()->update(['send_requested_at' => now(), 'send_requested_by' => $person->id]);
        $this->assertSame(0, app(DecisionSender::class)->run()['sent']);
        $this->assertNull(SubmissionDecision::sole()->sent_at);
    }

    public function test_the_line_of_the_person_goes_with_the_membership_and_with_the_submission(): void
    {
        $this->declare();
        $this->assertDatabaseCount('submission_editor_conflicts', 1);
        app(AnonymizeMember::class)($this->editor, now());
        $this->assertDatabaseCount('submission_editor_conflicts', 0);
        $this->assertTrue($this->submission->fresh()->editor_conflict);

        DB::table('submission_editor_conflicts')->insert(['submission_id' => $this->submission->id, 'user_id' => $this->admin->id]);
        $this->submission->delete();
        $this->assertDatabaseCount('submission_editor_conflicts', 0);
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
        $this->declare()->assertSessionHas('status', 'An admin decides this submission now. You no longer see it.');
        $this->declare()->assertSessionHas('status', 'An admin decides this submission now. You no longer see it.')->assertSessionHasNoErrors();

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
