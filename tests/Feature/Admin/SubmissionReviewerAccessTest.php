<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-08: who may choose and remove the reviewers, and the order of the refusals (403 role, 403 own, 404 draft, 404 other conference). */
class SubmissionReviewerAccessTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private Submission $submission;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        Mail::fake();
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->submission = Submission::factory()->create(['conference_id' => $this->conference->id]);
        $this->reviewer = User::factory()->withRoles(Role::Reviewer)->create();
    }

    private function storeUrl(?Submission $submission = null, string $slug = 'ernc28'): string
    {
        return '/admin/conference/'.$slug.'/submissions/'.($submission ?? $this->submission)->id.'/reviewers';
    }

    private function destroyUrl(SubmissionReview $review, ?Submission $submission = null, string $slug = 'ernc28'): string
    {
        return $this->storeUrl($submission, $slug).'/'.$review->id;
    }

    private function open(?Submission $submission = null): SubmissionReview
    {
        return SubmissionReview::factory()->create(['submission_id' => ($submission ?? $this->submission)->id, 'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id]);
    }

    /** @return array<string, array{Role}> */
    public static function passingRoles(): array
    {
        return ['conference team' => [Role::ConferenceTeam], 'admin' => [Role::Admin]];
    }

    #[DataProvider('passingRoles')]
    public function test_the_conference_team_and_an_admin_assign(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();

        $this->actingAs($user)->post($this->storeUrl(), ['reviewers' => [(string) $this->reviewer->id]])
            ->assertRedirect('/admin/conference/ernc28/submissions/'.$this->submission->id.'#reviews')->assertSessionHasNoErrors();

        $this->assertSame(1, SubmissionReview::count());
    }

    #[DataProvider('passingRoles')]
    public function test_the_conference_team_and_an_admin_remove(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();
        $review = $this->open();

        $this->actingAs($user)->delete($this->destroyUrl($review))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $review = $this->open();

        $this->post($this->storeUrl(), ['reviewers' => [(string) $this->reviewer->id]])->assertRedirect('/members/sign-in');
        $this->delete($this->destroyUrl($review))->assertRedirect('/members/sign-in');
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_the_final_editor_without_the_team_role_gets_403(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $review = $this->open();

        $this->actingAs($editor)->post($this->storeUrl(), ['reviewers' => [(string) $this->reviewer->id]])->assertForbidden();
        $this->actingAs($editor)->delete($this->destroyUrl($review))->assertForbidden();
        $this->assertSame(1, SubmissionReview::count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_other_roles_get_403(): void
    {
        $review = $this->open();
        $others = [
            User::factory()->create(),
            User::factory()->withRoles(Role::Editor)->create(),
            User::factory()->withRoles(Role::LectureTeam)->create(),
            User::factory()->withRoles(Role::DatabaseLead)->create(),
            User::factory()->withRoles(Role::Reviewer)->create(),
            User::factory()->withRoles(Role::Reviewer, Role::Editor)->create(),
        ];
        foreach ($others as $user) {
            $this->actingAs($user)->post($this->storeUrl(), ['reviewers' => [(string) $this->reviewer->id]])->assertForbidden();
            $this->actingAs($user)->delete($this->destroyUrl($review))->assertForbidden();
        }
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_an_unapproved_conference_team_member_gets_403(): void
    {
        $user = User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create();
        $review = $this->open();

        $this->actingAs($user)->post($this->storeUrl(), ['reviewers' => [(string) $this->reviewer->id]])->assertForbidden();
        $this->actingAs($user)->delete($this->destroyUrl($review))->assertForbidden();
    }

    #[DataProvider('passingRoles')]
    public function test_the_own_submission_answers_403_by_account_and_by_address(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create(['email' => 'Team.Person@Example.org']);
        $byAccount = Submission::factory()->forUser($user)->create(['conference_id' => $this->conference->id]);
        $byAddress = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => ' team.PERSON@example.ORG ']);
        $row = $this->open($byAccount);

        foreach ([$byAccount, $byAddress] as $own) {
            $this->actingAs($user)->post($this->storeUrl($own), ['reviewers' => [(string) $this->reviewer->id]])->assertForbidden();
        }
        $this->actingAs($user)->delete($this->destroyUrl($row, $byAccount))->assertForbidden();
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_a_draft_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $row = $this->open($draft);

        $this->actingAs($team)->post($this->storeUrl($draft), ['reviewers' => [(string) $this->reviewer->id]])->assertNotFound();
        $this->actingAs($team)->delete($this->destroyUrl($row, $draft))->assertNotFound();
    }

    public function test_a_submission_of_another_conference_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $other = Submission::factory()->create();
        $row = $this->open($other);

        $this->actingAs($team)->post($this->storeUrl($other), ['reviewers' => [(string) $this->reviewer->id]])->assertNotFound();
        $this->actingAs($team)->delete($this->destroyUrl($row, $other))->assertNotFound();
        $this->actingAs($team)->post($this->storeUrl($this->submission, 'nope'), ['reviewers' => [(string) $this->reviewer->id]])->assertNotFound();
    }

    public function test_a_review_of_another_submission_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $another = Submission::factory()->create(['conference_id' => $this->conference->id]);
        $row = $this->open($another);

        $this->actingAs($team)->delete($this->destroyUrl($row))->assertNotFound();
        $this->actingAs($team)->delete($this->storeUrl().'/abc')->assertNotFound();
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $row = $this->open();
        // The test run switches the check off; switch it back on for these requests.
        $this->app->instance('env', 'staging');

        $this->actingAs($team)->post($this->storeUrl(), ['reviewers' => [(string) $this->reviewer->id]])->assertStatus(419);
        $this->actingAs($team)->delete($this->destroyUrl($row))->assertStatus(419);
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_the_final_editor_sees_the_reviews_but_no_form_or_remove_button(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $row = $this->open();

        $page = $this->actingAs($editor)->get('/admin/conference/ernc28/submissions/'.$this->submission->id)->assertOk();
        $page->assertSee('has been asked. The review is open.');
        $page->assertDontSee('Assign the reviewers');
        $page->assertDontSee('Change the reviewers');
        $page->assertDontSee('/reviewers/'.$row->id, false);
        $page->assertDontSee('Make a member a reviewer');
    }

    public function test_make_a_member_a_reviewer_shows_for_admins_only(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $url = '/admin/conference/ernc28/submissions/'.$this->submission->id;

        $this->actingAs($admin)->get($url)->assertSee('Make a member a reviewer')->assertSee(route('admin.members.index'), false);
        $this->actingAs($team)->get($url)->assertDontSee('Make a member a reviewer');
        $this->actingAs($team)->get($url)->assertSee('Assign the reviewers');
    }

    /** R1-83: the same answer for a review that exists and one that does not, so nobody can count what they may not see. */
    public function test_a_refused_person_gets_the_same_answer_for_a_record_that_does_not_exist(): void
    {
        $review = $this->open();
        $author = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->submission->forceFill(['user_id' => $author->id])->save();
        $this->assertSame([403, 403], [
            $this->actingAs($author)->delete($this->destroyUrl($review))->getStatusCode(),
            $this->actingAs($author)->delete($this->storeUrl().'/999999')->getStatusCode(),
        ]);

        $member = User::factory()->create();
        foreach (['/admin/conference/ernc28/submissions/', '/admin/conference/nope/submissions/'] as $base) {
            foreach ([$this->submission->id, 999999] as $id) {
                $this->actingAs($member)->get($base.$id)->assertForbidden();
                $this->actingAs($member)->delete($base.$id.'/reviewers/'.$review->id)->assertForbidden();
            }
        }
        // A guest and a public page get what they always got.
        auth()->logout();
        $this->get('/admin/conference/ernc28/submissions/999999')->assertRedirect(route('login'));
        $this->get('/conferences/nope/submit')->assertNotFound();
        $this->actingAs($member)->get('/conferences/nope/submit')->assertNotFound();
        // Who may see the list still gets the true answer.
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->delete($this->storeUrl().'/999999')->assertNotFound();
        $this->assertDatabaseHas('submission_reviews', ['id' => $review->id]);
    }
}
