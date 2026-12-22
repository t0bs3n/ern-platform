<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R5-11: who may send one decision and all saved decisions, and what happens to the rows of a person's own submission. */
class SubmissionSendAccessTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->finished();
        $this->saved('accept');
    }

    /** @return list<array{string, string}> method and address of the three */
    private function addresses(?string $base = null): array
    {
        return [['post', ($base ?? $this->base()).'/decision/send'], ['get', $this->sendAllUrl()], ['post', $this->sendAllUrl()]];
    }

    private function nothingChanged(): void
    {
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
        $this->assertNull(SubmissionDecision::sole()->sent_at);
        $this->assertNull(SubmissionDecision::sole()->send_requested_at);
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
    }

    public function test_a_guest_is_sent_to_sign_in_on_all_three(): void
    {
        foreach ($this->addresses() as [$method, $url]) {
            $this->{$method}($url)->assertRedirect('/members/sign-in');
        }
        $this->nothingChanged();
    }

    public function test_roles_without_the_gate_get_403_on_all_three(): void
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
            foreach ($this->addresses() as [$method, $url]) {
                $this->actingAs($user)->{$method}($url)->assertForbidden();
            }
        }
        $this->nothingChanged();
    }

    public function test_the_final_editor_and_an_admin_pass_on_all_three(): void
    {
        foreach ([$this->editor, $this->admin] as $user) {
            $this->actingAs($user)->get($this->sendAllUrl())->assertOk()->assertSee('Send all saved decisions');
            $this->actingAs($user)->post($this->sendAllUrl())->assertRedirect('/admin/conference/ernc28/submissions')->assertSessionHasNoErrors();
        }
        // The first press marked the row; the second changed nothing.
        $this->assertNotNull(SubmissionDecision::sole()->send_requested_at);
        $this->actingAs($this->admin)->post($this->sendUrl(), ['decision' => SubmissionDecision::sole()->id])->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors();
        $this->assertSame(Submission::ACCEPTED, $this->submission->fresh()->status);
    }

    public function test_the_own_submission_is_refused_by_account_and_by_address_for_the_editor_and_an_admin(): void
    {
        $byAddress = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'other@example.org']);
        DB::table('submissions')->where('id', $byAddress->id)->update(['email' => strtoupper($this->editor->email)]);
        $this->saved('accept', $byAddress);

        foreach ([$this->editor, $this->admin] as $user) {
            $own = Submission::factory()->forUser($user)->create(['conference_id' => $this->conference->id]);
            $this->saved('accept', $own);
            $this->actingAs($user)->post($this->sendUrl($own))->assertForbidden();
            $this->assertSame(Submission::SUBMITTED, $own->fresh()->status);
        }
        $this->actingAs($this->editor)->post($this->sendUrl($byAddress))->assertForbidden();
        $this->assertSame(Submission::SUBMITTED, $byAddress->fresh()->status);
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_after_the_conflict_the_final_editor_and_an_admin_with_the_role_are_refused_and_an_admin_without_it_sends(): void
    {
        $both = User::factory()->withRoles(Role::Admin, Role::FinalEditor)->create();
        $this->submission->forceFill(['editor_conflict' => true])->save();

        $this->actingAs($this->editor)->post($this->sendUrl())->assertForbidden();
        $this->actingAs($both)->post($this->sendUrl())->assertForbidden();
        $this->nothingChanged();

        $this->actingAs($this->admin)->post($this->sendUrl(), ['decision' => SubmissionDecision::sole()->id])->assertSessionHasNoErrors();
        $this->assertSame(Submission::ACCEPTED, $this->submission->fresh()->status);
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_a_draft_another_conference_an_unknown_id_and_a_word_answer_404(): void
    {
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $other = Submission::factory()->create();
        foreach ([$this->editor, $this->admin] as $user) {
            foreach ([$this->base($draft), $this->base($other), '/admin/conference/ernc28/submissions/999999', '/admin/conference/ernc28/submissions/abc'] as $base) {
                $this->actingAs($user)->post($base.'/decision/send')->assertNotFound();
            }
            // An unknown conference.
            $this->actingAs($user)->get($this->sendAllUrl('ernc00'))->assertNotFound();
            $this->actingAs($user)->post($this->sendAllUrl('ernc00'))->assertNotFound();
        }
        $this->nothingChanged();
    }

    public function test_a_post_without_a_token_answers_419(): void
    {
        $this->app->instance('env', 'staging');

        foreach ([$this->sendUrl(), $this->sendAllUrl()] as $url) {
            $this->actingAs($this->editor)->withSession(['_token' => 'token'])->post($url, ['_token' => 'old'])->assertStatus(419);
        }
        $this->nothingChanged();
    }

    public function test_the_419_page_of_these_posts_is_the_plain_page_with_nothing_typed(): void
    {
        $this->app->instance('env', 'staging');

        $html = $this->actingAs($this->editor)->withSession(['_token' => 'token'])
            ->post($this->sendUrl(), ['_token' => 'old', 'feedback' => 'Typed Quokka words.'])->assertStatus(419)->getContent();

        $this->assertStringNotContainsString('Typed Quokka words.', $html);
        $this->assertStringNotContainsString($this->submission->reference, $html);
    }

    public function test_the_team_sees_the_column_and_the_history_but_no_button_and_no_card(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $done = $this->another();
        SubmissionDecision::factory()->sent()->create(['submission_id' => $done->id, 'decided_by' => $this->editor->id]);
        $done->forceFill(['status' => Submission::ACCEPTED])->save();

        $list = $this->actingAs($team)->get('/admin/conference/ernc28/submissions')->assertOk()->getContent();
        $this->assertStringContainsString('Sent to author', $list);
        $this->assertStringContainsString('1 December 2028', $list);
        $this->assertStringNotContainsString('Send all saved decisions', $list);
        $this->assertStringNotContainsString('saved and not sent', $list);

        $page = $this->actingAs($team)->get($this->base($done))->assertOk()->getContent();
        $this->assertStringContainsString('sent to the corresponding author', $page);
        $this->assertStringNotContainsString('Send to the author', $page);

        $saved = $this->actingAs($team)->get($this->base())->assertOk()->getContent();
        $this->assertStringNotContainsString('Send to the author', $saved);
    }
}
