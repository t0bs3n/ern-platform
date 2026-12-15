<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/** R5-13: who may delete a submission at once, and the password check. Time is pinned. Invented people only. */
class SubmissionDeleteAccessTest extends TestCase
{
    use ChangesSubmissionContact;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContact();
    }

    private function nothingDeleted(): void
    {
        $this->assertSame(1, Submission::where('id', $this->submission->id)->count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_guest_is_sent_to_sign_in_on_the_page_and_the_delete(): void
    {
        $this->get($this->deleteUrl())->assertRedirect('/members/sign-in');
        $this->delete($this->base())->assertRedirect('/members/sign-in');
        $this->nothingDeleted();
    }

    public function test_every_other_role_gets_403_and_never_the_password_page_even_with_a_fresh_password(): void
    {
        $others = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::LectureTeam)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(),
            $this->editor,
            $this->team,
        ];
        foreach ($others as $user) {
            $this->actingAs($user)->get($this->deleteUrl())->assertForbidden();
            $this->actingAs($user)->delete($this->base())->assertForbidden();
            $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user)->get($this->deleteUrl())->assertForbidden();
            $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user)->delete($this->base())->assertForbidden();
        }
        $this->nothingDeleted();
    }

    public function test_an_admin_without_a_fresh_password_is_sent_to_the_password_page_and_nothing_is_deleted(): void
    {
        $this->actingAs($this->admin)->get($this->deleteUrl())->assertRedirect(route('password.confirm'));
        $this->actingAs($this->admin)->delete($this->base())->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin)->delete($this->base())->assertRedirect(route('password.confirm'));

        $this->nothingDeleted();
    }

    public function test_an_admin_with_a_fresh_password_sees_the_page_and_deletes(): void
    {
        $this->sure()->get($this->deleteUrl())->assertOk()->assertSee('Delete this submission?');
        $this->sure()->delete($this->base())->assertRedirect('/admin/conference/ernc28/submissions')->assertSessionHas('status', 'The submission is deleted.');

        $this->assertSame(0, Submission::where('id', $this->submission->id)->count());
    }

    public function test_the_own_submission_by_account_and_by_address_is_refused_before_the_password_page(): void
    {
        $byAccount = Submission::factory()->forUser($this->admin)->create(['conference_id' => $this->conference->id]);
        $byAddress = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'other@example.org']);
        DB::table('submissions')->where('id', $byAddress->id)->update(['email' => strtoupper($this->admin->email)]);

        foreach ([$byAccount, $byAddress] as $row) {
            $this->actingAs($this->admin)->get($this->deleteUrl($row))->assertForbidden();
            $this->actingAs($this->admin)->delete($this->base($row))->assertForbidden();
            $this->sure()->get($this->deleteUrl($row))->assertForbidden();
            $this->sure()->delete($this->base($row))->assertForbidden();
            $this->assertSame(1, Submission::where('id', $row->id)->count());
        }
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_draft_another_conference_an_unknown_id_and_a_word_answer_404(): void
    {
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $other = Submission::factory()->create();
        foreach ([$this->base($draft), $this->base($other), '/admin/conference/ernc28/submissions/999999', '/admin/conference/ernc28/submissions/abc'] as $base) {
            $this->sure()->get($base.'/delete')->assertNotFound();
            $this->sure()->delete($base)->assertNotFound();
        }
        $this->assertSame(1, Submission::where('id', $draft->id)->count());
        $this->assertSame(1, Submission::where('id', $other->id)->count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_delete_without_a_token_answers_419(): void
    {
        $this->app->instance('env', 'staging');

        $this->sure()->withSession(['_token' => 'token'])->delete($this->base(), ['_token' => 'old'])->assertStatus(419);

        $this->nothingDeleted();
    }

    public function test_the_page_shows_the_delete_link_for_an_admin_only(): void
    {
        $this->actingAs($this->admin)->get($this->base())->assertOk()->assertSee('Delete this submission');
        $this->actingAs($this->team)->get($this->base())->assertOk()->assertDontSee('Delete this submission')->assertDontSee('/delete');
        $this->actingAs($this->editor)->get($this->base())->assertOk()->assertDontSee('Delete this submission');
    }

    public function test_a_get_on_the_delete_address_changes_nothing_and_a_post_is_not_allowed(): void
    {
        $this->sure()->get($this->deleteUrl())->assertOk();
        $this->sure()->post($this->deleteUrl())->assertStatus(405);

        $this->nothingDeleted();
    }
}
