<?php

namespace Tests\Feature\Admin;

use App\Conference\AbstractFromSubmission;
use App\Conference\AbstractFromSubmissionRefused;
use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesAcceptedSubmissions;
use Tests\TestCase;

/** R5-14: who may open and press "Create abstract drafts from the accepted submissions". Time is pinned. Invented people only. */
class SubmissionAbstractsAccessTest extends TestCase
{
    use MakesAcceptedSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccepted();
        $this->accepted();
    }

    private function nothingMade(): void
    {
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertNull(Submission::whereNotNull('abstract_made_at')->first());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_guest_is_sent_to_sign_in_on_both_addresses(): void
    {
        $this->get($this->abstractsUrl())->assertRedirect('/members/sign-in');
        $this->post($this->abstractsUrl())->assertRedirect('/members/sign-in');
        $this->nothingMade();
    }

    public function test_a_member_an_editor_a_lecture_team_member_a_database_lead_and_a_reviewer_get_403_on_both(): void
    {
        $others = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::LectureTeam)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
        ];
        foreach ($others as $user) {
            $this->actingAs($user)->get($this->abstractsUrl())->assertForbidden();
            $this->actingAs($user)->post($this->abstractsUrl())->assertForbidden();
        }
        $this->nothingMade();
    }

    public function test_the_final_editor_without_the_team_role_gets_403_on_both_and_sees_no_card(): void
    {
        $this->actingAs($this->editor)->get($this->abstractsUrl())->assertForbidden();
        $this->actingAs($this->editor)->post($this->abstractsUrl())->assertForbidden();
        $this->actingAs($this->editor)->get('/admin/conference/ernc28/submissions')->assertOk()->assertDontSee('Book of Abstracts');
        $this->nothingMade();
    }

    public function test_an_unapproved_team_member_gets_403(): void
    {
        $user = User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($user)->get($this->abstractsUrl())->assertForbidden();
        $this->actingAs($user)->post($this->abstractsUrl())->assertForbidden();
        $this->nothingMade();
    }

    public function test_the_conference_team_and_an_admin_pass_on_both(): void
    {
        $this->actingAs($this->team)->get($this->abstractsUrl())->assertOk();
        $this->actingAs($this->admin)->get($this->abstractsUrl())->assertOk();
        $this->press($this->team)->assertRedirect();
        $this->assertSame(1, ConferenceAbstract::count());
        $this->accepted();
        $this->press($this->admin)->assertRedirect();
        $this->assertSame(2, ConferenceAbstract::count());
    }

    public function test_the_own_submission_is_never_counted_or_copied_by_account_and_by_address_in_any_case_for_the_team_and_an_admin(): void
    {
        foreach ([[Role::ConferenceTeam, 'team.person@example.org'], [Role::Admin, 'admin.person@example.org']] as [$role, $address]) {
            $user = User::factory()->withRoles($role)->create(['email' => ucfirst($address)]);
            $byAccount = $this->accepted(['user_id' => $user->id, 'email' => 'someone.else'.$role->value.'@example.org', 'title' => 'Owned by account '.$role->value]);
            $byAddress = $this->accepted(['email' => strtoupper($address), 'title' => 'Owned by address '.$role->value]);

            // Everything that waits, less the two rows of this person: the row of setUp() the first time, the other person's two rows the second time.
            $count = AbstractFromSubmission::count($this->conference, $user);
            $this->assertSame(Submission::where('status', Submission::ACCEPTED)->whereNull('abstract_made_at')->count() - 2, $count);
            $page = $this->actingAs($user)->get($this->abstractsUrl())->assertOk()->getContent();
            $this->assertStringNotContainsString($byAccount->title, $page);
            $this->assertStringNotContainsString($byAddress->title, $page);
            // The person is told that their own ones wait for somebody else.
            $this->assertStringContainsString('Your own accepted submissions are not counted here. Ask another member of the conference team to create the draft.', $page);
            $this->actingAs($user)->get('/admin/conference/ernc28/submissions')->assertOk()->assertSee($count.' accepted submission');

            $answer = $this->press($user);
            $this->assertStringNotContainsString('Owned by', (string) session('status'));
            $this->assertSame(0, ConferenceAbstract::whereIn('title', [$byAccount->title, $byAddress->title])->count());
            $this->assertNull($byAccount->fresh()->conference_abstract_id);
            $this->assertNull($byAddress->fresh()->abstract_made_at);
            $answer->assertRedirect();
        }

        // The team's own two rows were made by the admin, who does not own them; the admin's own two wait for another person.
        $this->assertSame(2, ConferenceAbstract::where('title', 'like', 'Owned by%')->count());
        $other = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->press($other)->assertRedirect();
        $this->assertSame(4, ConferenceAbstract::where('title', 'like', 'Owned by%')->count());
    }

    public function test_a_role_lost_after_the_page_was_shown_is_refused_inside_the_transaction(): void
    {
        $this->team->load('roles');
        $this->assertTrue($this->team->hasRole(Role::ConferenceTeam));
        $this->team->roles()->delete();

        try {
            (new AbstractFromSubmission)->createAll($this->conference, $this->team);
            $this->fail('A person without the role must be refused.');
        } catch (AbstractFromSubmissionRefused $refused) {
            $this->assertSame(403, $refused->abort);
        }
        $this->nothingMade();
    }

    public function test_an_unknown_conference_answers_404(): void
    {
        $this->actingAs($this->team)->get($this->abstractsUrl('nowhere'))->assertNotFound();
        $this->actingAs($this->team)->post($this->abstractsUrl('nowhere'))->assertNotFound();
        $this->nothingMade();
    }

    public function test_a_post_without_a_csrf_token_answers_419_and_creates_nothing(): void
    {
        $this->app->instance('env', 'staging');

        $this->actingAs($this->team)->withSession(['_token' => 'token'])->post($this->abstractsUrl(), ['_token' => 'old'])->assertStatus(419);
        $this->nothingMade();
    }

    public function test_put_and_delete_answer_405(): void
    {
        $this->actingAs($this->team)->put($this->abstractsUrl())->assertStatus(405);
        $this->actingAs($this->team)->delete($this->abstractsUrl())->assertStatus(405);
        $this->nothingMade();
    }

    public function test_the_get_changes_nothing(): void
    {
        $before = Submission::query()->orderBy('id')->get()->map->getAttributes()->all();
        $this->actingAs($this->team)->get($this->abstractsUrl())->assertOk();
        $this->assertSame($before, Submission::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->nothingMade();
    }
}
