<?php

namespace Tests\Feature\Admin;

use App\Conference\ReviewerAssignment;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: a saved round-1 decision locks the reviews, through the one rule ReviewerAssignment::isOpenFor(). Time is pinned. */
class DecisionLocksReviewsTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    private User $reviewer;

    private SubmissionReview $done;

    private SubmissionReview $open;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
        $this->reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $this->done = SubmissionReview::factory()->done('accept')->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $this->open = $this->openReview();
    }

    public function test_is_open_for_is_false_with_a_saved_round_one_decision_sent_or_not_and_true_after_removal(): void
    {
        $this->assertTrue(ReviewerAssignment::isOpenFor($this->submission->fresh()));

        $row = SubmissionDecision::factory()->create(['submission_id' => $this->submission->id]);
        $this->assertFalse(ReviewerAssignment::isOpenFor($this->submission->fresh()));
        $row->delete();
        $this->assertTrue(ReviewerAssignment::isOpenFor($this->submission->fresh()));

        SubmissionDecision::factory()->sent()->create(['submission_id' => $this->submission->id]);
        $this->assertFalse(ReviewerAssignment::isOpenFor($this->submission->fresh()));
    }

    public function test_a_round_two_row_alone_does_not_count_and_the_status_still_does(): void
    {
        SubmissionDecision::factory()->result('accept', 2)->create(['submission_id' => $this->submission->id]);
        $this->assertTrue(ReviewerAssignment::isOpenFor($this->submission->fresh()));

        $this->submission->forceFill(['status' => Submission::REVISED])->save();
        $this->assertFalse(ReviewerAssignment::isOpenFor($this->submission->fresh()));
    }

    public function test_the_preloaded_flag_is_used_without_a_query_and_a_fresh_row_asks_the_database(): void
    {
        SubmissionDecision::factory()->create(['submission_id' => $this->submission->id]);
        $loaded = Submission::query()->whereKey($this->submission->id)->withExists(['decisions as has_round_one_decision' => fn ($q) => $q->where('round', 1)])->first();

        DB::enableQueryLog();
        $this->assertFalse(ReviewerAssignment::isOpenFor($loaded));
        $this->assertCount(0, DB::getQueryLog());
        $this->assertFalse(ReviewerAssignment::isOpenFor($this->submission->fresh()));
        $this->assertGreaterThanOrEqual(1, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_a_review_save_and_a_hand_back_are_refused_and_change_nothing(): void
    {
        $this->save($this->editor)->assertSessionHasNoErrors();
        $closed = 'The final editor has decided. Your review can no longer be changed.';

        $this->actingAs($this->reviewer)->put('/admin/conference/reviews/'.$this->done->id, ['recommendation' => 'reject', 'comments' => 'Changed my mind.'])
            ->assertSessionHasErrors(['review' => $closed]);
        $this->actingAs($this->reviewer)->post('/admin/conference/reviews/'.$this->done->id.'/conflict')->assertSessionHasErrors(['review' => $closed]);

        $row = $this->done->fresh();
        $this->assertSame(['done', 'accept', 'An invented comment about the abstract.'], [$row->status, $row->recommendation, $row->comments]);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_assign_and_remove_are_refused(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $other = User::factory()->withRoles(Role::Reviewer)->create();
        $this->save($this->editor)->assertSessionHasNoErrors();

        $this->actingAs($team)->post($this->base().'/reviewers', ['reviewers' => [(string) $other->id]])->assertSessionHasErrors(['reviewers' => ReviewerAssignment::CLOSED]);
        $this->actingAs($team)->delete($this->base().'/reviewers/'.$this->open->id)->assertSessionHasErrors(['reviewers' => ReviewerAssignment::CLOSED]);

        $this->assertSame(2, SubmissionReview::count());
        $this->assertNotNull($this->open->fresh());
    }

    public function test_my_reviews_shows_closed_for_a_finished_review_and_leaves_out_an_open_one(): void
    {
        $this->save($this->editor)->assertSessionHasNoErrors();
        $reviewer = $this->open->reviewer;

        $mine = $this->actingAs($this->reviewer)->get('/admin/conference/reviews')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<td>Closed<\/td>/', $mine);
        $theirs = $this->actingAs($reviewer)->get('/admin/conference/reviews')->assertOk()->getContent();
        $this->assertStringNotContainsString($this->submission->title, $theirs);
        $this->actingAs($reviewer)->get('/admin/conference/reviews/'.$this->open->id)->assertOk()->assertSee('The final editor has decided. Your review can no longer be changed.');
    }

    public function test_the_review_page_says_the_final_editor_has_decided_and_hides_the_form(): void
    {
        $this->save($this->editor)->assertSessionHasNoErrors();

        $html = $this->actingAs($this->reviewer)->get('/admin/conference/reviews/'.$this->done->id)->assertOk()->getContent();

        $this->assertStringContainsString('The final editor has decided. Your review can no longer be changed.', $html);
        $this->assertStringNotContainsString('Save the review', $html);
    }

    public function test_my_reviews_asks_the_database_the_same_number_of_times_for_one_row_and_for_seven(): void
    {
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($this->reviewer)->get('/admin/conference/reviews')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        // The first request also loads the roles and the saved count of the signed-in person.
        $count();
        $one = $count();

        for ($i = 0; $i < 6; $i++) {
            $submission = Submission::factory()->create(['conference_id' => $this->conference->id]);
            SubmissionReview::factory()->done()->create(['submission_id' => $submission->id, 'reviewer_id' => $this->reviewer->id]);
            if ($i % 2 === 0) {
                SubmissionDecision::factory()->create(['submission_id' => $submission->id]);
            }
        }

        $this->assertSame($one, $count());
    }

    public function test_the_team_page_hides_the_reviewer_form_once_a_decision_is_saved(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $before = $this->page($team);
        $this->assertStringContainsString('Change the reviewers', $before);

        $this->save($this->editor)->assertSessionHasNoErrors();
        $after = $this->page($team);

        $this->assertStringNotContainsString('Change the reviewers', $after);
        $this->assertStringNotContainsString('Assign the reviewers', $after);
    }
}
