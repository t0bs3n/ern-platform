<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: who may save, change and hand over the final decision, and the order of the refusals. */
class SubmissionDecisionAccessTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
        $this->finished();
    }

    private string $putDo = 'save';

    /** @return list<array{string, string}> method and tail of the four addresses */
    private function addresses(): array
    {
        return [['put', '/decision'], ['delete', '/decision'], ['post', '/editor-conflict'], ['delete', '/editor-conflict']];
    }

    private function act(User $user, string $method, string $tail, ?string $base = null)
    {
        $data = $method === 'put' ? ['do' => $this->putDo, 'result' => 'accept', 'feedback' => 'Note.'] : [];

        return $this->actingAs($user)->{$method}(($base ?? $this->base()).$tail, $data);
    }

    public function test_a_guest_is_sent_to_sign_in_on_all_four(): void
    {
        foreach ($this->addresses() as [$method, $tail]) {
            $this->{$method}($this->base().$tail)->assertRedirect('/members/sign-in');
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_roles_without_the_gate_get_403_on_all_four(): void
    {
        $others = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::LectureTeam)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(),
            User::factory()->withRoles(Role::ConferenceTeam)->create(),
            User::factory()->unapproved()->withRoles(Role::FinalEditor)->create(),
        ];
        foreach ($others as $user) {
            foreach ($this->addresses() as [$method, $tail]) {
                $this->act($user, $method, $tail)->assertForbidden();
            }
        }
        $this->assertSame(0, SubmissionDecision::count());
        $this->assertSame(0, ContentLog::count());
        $this->assertFalse($this->submission->fresh()->editor_conflict);
    }

    public function test_the_final_editor_and_an_admin_save_and_change(): void
    {
        foreach ([$this->editor, $this->admin] as $user) {
            $this->save($user)->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors();
            $this->assertSame(1, SubmissionDecision::count());
            $this->actingAs($user)->delete($this->base().'/decision', ['decision' => SubmissionDecision::sole()->id])->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors();
            $this->assertSame(0, SubmissionDecision::count());
        }
    }

    public function test_the_own_submission_is_refused_by_account_for_the_editor_and_an_admin(): void
    {
        foreach ([$this->editor, $this->admin] as $user) {
            $own = Submission::factory()->forUser($user)->create(['conference_id' => $this->conference->id]);
            $this->finished($own);
            foreach ($this->addresses() as [$method, $tail]) {
                $this->act($user, $method, $tail, $this->base($own))->assertForbidden();
            }
            $this->assertFalse($own->fresh()->editor_conflict);
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_the_own_submission_is_refused_by_address_in_any_case(): void
    {
        $own = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'other@example.org']);
        DB::table('submissions')->where('id', $own->id)->update(['email' => strtoupper($this->editor->email)]);
        $this->finished($own);
        $both = User::factory()->withRoles(Role::Admin)->create(['email' => 'MixedCase.Admin@Example.Test']);
        $ownAdmin = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'x@example.org']);
        DB::table('submissions')->where('id', $ownAdmin->id)->update(['email' => 'mixedcase.admin@example.test']);

        foreach ($this->addresses() as [$method, $tail]) {
            $this->act($this->editor, $method, $tail, $this->base($own))->assertForbidden();
            $this->act($both, $method, $tail, $this->base($ownAdmin))->assertForbidden();
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_after_the_conflict_the_final_editor_is_refused_and_an_admin_without_the_role_passes(): void
    {
        $this->submission->forceFill(['editor_conflict' => true])->save();

        $this->save($this->editor)->assertForbidden();
        $this->actingAs($this->editor)->delete($this->base().'/decision')->assertForbidden();
        $this->assertSame(0, SubmissionDecision::count());

        $this->save($this->admin)->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors();
        $this->assertSame($this->admin->id, SubmissionDecision::first()->decided_by);
        $this->actingAs($this->admin)->delete($this->base().'/decision', ['decision' => SubmissionDecision::sole()->id])->assertSessionHasNoErrors();
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_an_admin_who_also_holds_the_final_editor_role_is_refused_after_the_conflict(): void
    {
        $both = User::factory()->withRoles(Role::Admin, Role::FinalEditor)->create();
        $this->submission->forceFill(['editor_conflict' => true])->save();

        $this->save($both)->assertForbidden();
        $this->actingAs($both)->delete($this->base().'/decision')->assertForbidden();
        $this->assertSame(0, SubmissionDecision::count());

        // A holder of the final editor role cannot lift the conflict either, even as an admin: another admin does (Tobi, 15 December 2026).
        $this->actingAs($both)->delete($this->base().'/editor-conflict')->assertForbidden();
        $this->assertTrue($this->submission->fresh()->editor_conflict);

        // Before the conflict this person passes.
        $this->submission->forceFill(['editor_conflict' => false])->save();
        $this->save($both)->assertSessionHasNoErrors();
        $this->assertSame(1, SubmissionDecision::count());
    }

    public function test_only_the_final_editor_declares_and_only_an_admin_clears(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($this->admin)->post($this->base().'/editor-conflict')->assertForbidden();
        $this->actingAs($team)->post($this->base().'/editor-conflict')->assertForbidden();
        $this->assertFalse($this->submission->fresh()->editor_conflict);

        $this->actingAs($this->editor)->post($this->base().'/editor-conflict')->assertRedirect('/admin/conference/ernc28/submissions');
        $this->assertTrue($this->submission->fresh()->editor_conflict);

        $this->actingAs($this->editor)->delete($this->base().'/editor-conflict')->assertForbidden();
        $this->actingAs($team)->delete($this->base().'/editor-conflict')->assertForbidden();
        $this->assertTrue($this->submission->fresh()->editor_conflict);

        $this->actingAs($this->admin)->delete($this->base().'/editor-conflict')->assertRedirect($this->base().'#decision');
        $this->assertFalse($this->submission->fresh()->editor_conflict);
    }

    public function test_a_draft_another_conference_an_unknown_id_and_a_word_answer_404(): void
    {
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $other = Submission::factory()->create();
        foreach ([$this->editor, $this->admin] as $user) {
            foreach ($this->addresses() as [$method, $tail]) {
                $this->act($user, $method, $tail, $this->base($draft))->assertStatus($this->expectedFor($user, $method, $tail));
                $this->act($user, $method, $tail, $this->base($other))->assertNotFound();
                $this->act($user, $method, $tail, '/admin/conference/ernc28/submissions/999999')->assertNotFound();
                $this->act($user, $method, $tail, '/admin/conference/ernc28/submissions/abc')->assertNotFound();
            }
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    /** For a draft the role check comes first (403), then the page (404): an admin cannot declare, the final editor cannot clear. */
    private function expectedFor(User $user, string $method, string $tail): int
    {
        if ($tail === '/editor-conflict' && $method === 'post') {
            return $user->hasRole(Role::FinalEditor) ? 404 : 403;
        }
        if ($tail === '/editor-conflict') {
            return $user->hasRole(Role::Admin) ? 404 : 403;
        }

        return 404;
    }

    public function test_a_post_without_a_token_answers_419(): void
    {
        $this->app->instance('env', 'staging');

        foreach ($this->addresses() as [$method, $tail]) {
            $this->actingAs($this->editor)->withSession(['_token' => 'token'])->{$method}($this->base().$tail, ['_token' => 'old'])->assertStatus(419);
        }
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_the_conference_team_sees_the_saved_decision_and_the_preview_but_no_form(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->save($this->editor, ['feedback' => 'Teamvisible Quokka note.'])->assertSessionHasNoErrors();

        $html = $this->page($team);

        foreach (['Decision: Acceptance', 'saved, not sent yet', 'Teamvisible Quokka note.', 'Preview of the e-mail to the author'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['Change the decision', 'Save the decision', 'Take over the reviewer comments', 'Hand this decision to an admin', 'Let the final editor decide again'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    public function test_the_forms_show_only_where_the_policy_allows_them(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $html = $this->page($team);
        $this->assertStringNotContainsString('Save the decision', $html);
        $this->assertStringContainsString('1 of 1 assigned reviews are finished.', $this->page($this->editor));

        $editorHtml = $this->page($this->editor);
        $this->assertStringContainsString('Save the decision', $editorHtml);
        $this->assertStringContainsString('Hand this decision to an admin', $editorHtml);
        $adminHtml = $this->page($this->admin);
        $this->assertStringContainsString('Save the decision', $adminHtml);
        $this->assertStringNotContainsString('Hand this decision to an admin', $adminHtml);
    }

    public function test_the_take_over_follows_the_same_refusals(): void
    {
        // "Take over the reviewer comments" (do=take) shows the reviewers' text, so it is refused exactly like saving.
        $this->putDo = 'take';
        $both = User::factory()->withRoles(Role::Admin, Role::FinalEditor)->create();
        foreach ([User::factory()->withRoles(Role::ConferenceTeam)->create(), User::factory()->withRoles(Role::Reviewer)->create()] as $user) {
            $this->act($user, 'put', '/decision')->assertForbidden()->assertSessionMissing('_old_input');
        }
        $this->submission->forceFill(['editor_conflict' => true])->save();
        $this->act($both, 'put', '/decision')->assertForbidden()->assertSessionMissing('_old_input');
        $this->assertSame(0, SubmissionDecision::count());
    }

    /** The rule itself, not only the page: FinalDecision asks a second time, so the page alone would not show a broken rule. */
    public function test_only_an_admin_who_is_not_the_final_editor_may_let_the_final_editor_decide_again(): void
    {
        $may = fn (Role ...$roles): bool => Gate::forUser(User::factory()->withRoles(...$roles)->create())->allows('clearEditorConflict', $this->submission->fresh());

        $this->assertTrue($may(Role::Admin));
        $this->assertFalse($may(Role::Admin, Role::FinalEditor));
        $this->assertFalse($may(Role::FinalEditor));
        $this->assertFalse($may(Role::ConferenceTeam));
        $this->assertFalse($may());
    }
}
