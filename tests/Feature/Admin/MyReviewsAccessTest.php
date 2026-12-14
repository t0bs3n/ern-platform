<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-09: who may open "My reviews" and the review form. The row's own reviewer only; every other row answers 404. */
class MyReviewsAccessTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private Submission $submission;

    private User $reviewer;

    private SubmissionReview $row;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->submission = Submission::factory()->create(['conference_id' => $this->conference->id]);
        $this->reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $this->row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
    }

    private function url(?SubmissionReview $row = null, string $tail = ''): string
    {
        return '/admin/conference/reviews/'.($row ?? $this->row)->id.$tail;
    }

    /** @return list<array{string, string}> the four addresses with their method */
    private function addresses(): array
    {
        return [['get', $this->url()], ['put', $this->url()], ['get', $this->url(null, '/conflict')], ['post', $this->url(null, '/conflict')], ['get', '/admin/conference/reviews']];
    }

    private function body(): array
    {
        return ['recommendation' => 'accept', 'comments' => 'An invented comment.'];
    }

    public function test_guest_is_sent_to_sign_in_on_every_address(): void
    {
        foreach ($this->addresses() as [$method, $url]) {
            $this->{$method}($url, $method === 'get' ? [] : $this->body())->assertRedirect(route('login'));
        }
    }

    /** @return array<string, array{list<Role>}> */
    public static function refusedRoles(): array
    {
        return [
            'member' => [[]],
            'editor' => [[Role::Editor]],
            'lecture team' => [[Role::LectureTeam]],
            'database lead' => [[Role::DatabaseLead]],
            'conference team without reviewer' => [[Role::ConferenceTeam]],
            'final editor without reviewer' => [[Role::FinalEditor]],
        ];
    }

    /** @param  list<Role>  $roles */
    #[DataProvider('refusedRoles')]
    public function test_roles_without_the_reviewer_role_get_403_on_every_address(array $roles): void
    {
        $user = User::factory()->withRoles(...$roles)->create();

        foreach ($this->addresses() as [$method, $url]) {
            $this->actingAs($user)->{$method}($url, $method === 'get' ? [] : $this->body())->assertForbidden();
        }
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_unapproved_reviewer_gets_403(): void
    {
        $user = User::factory()->unapproved()->withRoles(Role::Reviewer)->create();
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $user->id]);

        $this->actingAs($user)->get('/admin/conference/reviews')->assertForbidden();
    }

    public function test_reviewer_opens_my_reviews_and_route_is_not_shadowed_by_conference_slug(): void
    {
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews')->assertOk()->assertSee('My reviews')->assertSee($this->submission->reference);
        $this->actingAs($this->reviewer)->get($this->url())->assertOk();
    }

    public function test_another_reviewers_row_answers_404_on_show_update_and_conflict(): void
    {
        $other = User::factory()->withRoles(Role::Reviewer)->create();

        foreach ($this->addresses() as [$method, $url]) {
            if ($url === '/admin/conference/reviews') {
                continue;
            }
            $this->actingAs($other)->{$method}($url, $method === 'get' ? [] : $this->body())->assertNotFound();
        }
        $this->assertSame('open', $this->row->fresh()->status);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_admin_who_is_not_the_reviewer_gets_404_on_the_row(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->get('/admin/conference/reviews')->assertOk()->assertSee('You have no reviews yet.');
        foreach ($this->addresses() as [$method, $url]) {
            if ($url !== '/admin/conference/reviews') {
                $this->actingAs($admin)->{$method}($url, $method === 'get' ? [] : $this->body())->assertNotFound();
            }
        }
    }

    public function test_admin_with_reviewer_role_who_is_assigned_can_review(): void
    {
        $admin = User::factory()->withRoles(Role::Admin, Role::Reviewer)->create();
        $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $admin->id]);

        $this->actingAs($admin)->get($this->url($row))->assertOk();
        $this->actingAs($admin)->put($this->url($row), $this->body())->assertRedirect($this->url($row));
        $this->assertSame('done', $row->fresh()->status);
    }

    public function test_team_and_final_editor_who_also_review_are_reviewers_here(): void
    {
        foreach ([Role::ConferenceTeam, Role::FinalEditor] as $role) {
            $user = User::factory()->withRoles($role, Role::Reviewer)->create();
            $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $user->id]);

            $this->actingAs($user)->get($this->url($row))->assertOk();
            $this->actingAs($this->reviewer)->get($this->url($row))->assertNotFound();
        }
    }

    public function test_handed_back_row_answers_404(): void
    {
        $this->row->forceFill(['status' => 'conflict'])->save();

        foreach ($this->addresses() as [$method, $url]) {
            if ($url !== '/admin/conference/reviews') {
                $this->actingAs($this->reviewer)->{$method}($url, $method === 'get' ? [] : $this->body())->assertNotFound();
            }
        }
    }

    public function test_removed_row_answers_404(): void
    {
        $url = $this->url();
        $this->row->delete();

        $this->actingAs($this->reviewer)->get($url)->assertNotFound();
        $this->actingAs($this->reviewer)->put($url, $this->body())->assertNotFound();
        $this->actingAs($this->reviewer)->post($url.'/conflict')->assertNotFound();
    }

    public function test_row_of_a_draft_submission_answers_404(): void
    {
        $this->submission->forceFill(['status' => Submission::DRAFT])->save();

        $this->actingAs($this->reviewer)->get($this->url())->assertNotFound();
    }

    public function test_non_numeric_id_answers_404(): void
    {
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews/abc')->assertNotFound();
        $this->actingAs($this->reviewer)->put('/admin/conference/reviews/1x', $this->body())->assertNotFound();
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews/1x/conflict')->assertNotFound();
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews/99999')->assertNotFound();
    }

    public function test_reviewer_who_sent_end_my_membership_gets_404_on_the_row_and_an_empty_list(): void
    {
        $this->reviewer->forceFill(['membership_end_requested_at' => now()])->save();

        $this->actingAs($this->reviewer)->get($this->url())->assertNotFound();
        $this->actingAs($this->reviewer)->put($this->url(), $this->body())->assertNotFound();
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews')->assertOk()->assertSee('You have no reviews yet.');
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_reviewer_who_lost_the_role_is_refused(): void
    {
        $this->reviewer->roles()->where('role', Role::Reviewer->value)->delete();
        $user = User::query()->find($this->reviewer->id);

        $this->actingAs($user)->get('/admin/conference/reviews')->assertForbidden();
        $this->actingAs($user)->get($this->url())->assertForbidden();
    }

    public function test_own_submission_after_address_change_answers_403(): void
    {
        $this->submission->forceFill(['email' => strtoupper($this->reviewer->email)])->save();

        foreach ($this->addresses() as [$method, $url]) {
            if ($url !== '/admin/conference/reviews') {
                $this->actingAs($this->reviewer)->{$method}($url, $method === 'get' ? [] : $this->body())->assertForbidden();
            }
        }
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_post_without_csrf_token_is_refused(): void
    {
        // The test run switches the check off; switch it back on for these requests.
        $this->app->instance('env', 'staging');

        $this->actingAs($this->reviewer)->put($this->url(), $this->body())->assertStatus(419);
        $this->actingAs($this->reviewer)->post($this->url(null, '/conflict'))->assertStatus(419);
        $this->assertSame('open', $this->row->fresh()->status);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_conference_named_reviews_cannot_be_created(): void
    {
        $this->assertContains('reviews', Conference::RESERVED_SLUGS);
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->post('/admin/conference', [
            'name' => 'REVIEWS', 'theme' => 'A theme', 'place' => 'Somewhere', 'mode' => 'Hybrid',
            'start_date' => '2029-06-01', 'end_date' => '2029-06-02', 'timezone' => 'UTC', 'time_label' => 'UTC',
        ])->assertSessionHasErrors('name');
        $this->assertFalse(Conference::where('slug', 'reviews')->exists());
    }
}
