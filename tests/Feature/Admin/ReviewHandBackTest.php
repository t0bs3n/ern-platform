<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\FinalDecision;
use App\Conference\OwnReview;
use App\Conference\ReviewerAssignmentException;
use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R5-09: handing an assignment back for a conflict of interest. Time is pinned. */
class ReviewHandBackTest extends TestCase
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

    private function url(string $tail = '/conflict'): string
    {
        return '/admin/conference/reviews/'.$this->row->id.$tail;
    }

    public function test_confirmation_page_wording_and_get_changes_nothing(): void
    {
        Mail::fake();

        $this->actingAs($this->reviewer)->get($this->url())->assertOk()
            ->assertSee('Hand this review back?')
            ->assertSee('The conference team chooses someone else. You are not asked for a reason. Afterward you no longer see this submission, in any role.')
            ->assertSee('Hand back the review')->assertSee('Cancel')
            ->assertSee('href="'.route('admin.conference.reviews.show', $this->row).'"', false)
            ->assertDontSee('name="reason"', false)->assertDontSee('<textarea', false);

        $this->assertSame('open', $this->row->fresh()->status);
        $this->assertSame(0, ContentLog::count());
        Mail::assertNothingSent();
    }

    public function test_hand_back_empties_text_keeps_reviewer_and_writes_log_line(): void
    {
        $this->row->forceFill(['status' => 'done', 'recommendation' => 'reject', 'comments' => 'Wombat Secret Words', 'completed_at' => now()])->save();
        Mail::fake();

        $this->actingAs($this->reviewer)->post($this->url())
            ->assertRedirect(route('admin.conference.reviews.index'))->assertSessionHas('status', 'Handed back. The conference team chooses someone else.');

        $row = $this->row->fresh();
        $this->assertSame(['conflict', null, null, null], [$row->status, $row->recommendation, $row->comments, $row->completed_at]);
        $this->assertSame($this->reviewer->id, $row->reviewer_id);

        $log = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_SUBMISSION, ContentLog::CONFLICT, $this->reviewer->id, $this->submission->id], [$log->kind, $log->action, $log->actor_id, $log->item_id]);
        $this->assertStringNotContainsString('Wombat', json_encode($log->getAttributes()));
        $this->assertSame('Handed back a review of submission '.$this->submission->id.': conflict of interest', LogLines::describe('content', $log));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $this->followingRedirects()->actingAs($this->reviewer)->post($this->url('/conflict'))->assertNotFound();
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews')->assertOk()->assertSee('You have no reviews yet.');
    }

    /** R5-45: the conflict belongs to the person, whatever other role they hold. */
    public function test_who_hands_back_a_review_is_out_of_the_submission_in_every_role(): void
    {
        $other = User::factory()->withRoles(Role::Reviewer)->create();
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $other->id, 'status' => 'done',
            'recommendation' => 'accept', 'comments' => 'Wombat Secret Words', 'completed_at' => now()]);
        $page = '/admin/conference/ernc28/submissions/'.$this->submission->id;

        foreach ([Role::FinalEditor, Role::ConferenceTeam, Role::Admin] as $role) {
            $person = User::factory()->withRoles(Role::Reviewer, $role)->create();
            $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $person->id]);
            $this->flushSession();
            $this->actingAs($person)->get($page)->assertOk();

            $this->post('/admin/conference/reviews/'.$row->id.'/conflict')->assertRedirect(route('admin.conference.reviews.index'));

            $this->get($page)->assertForbidden();
            $this->put($page.'/decision', ['outcome' => 'reject', 'message' => 'No'])->assertForbidden();
            $this->get('/admin/conference/ernc28/submissions')->assertOk()->assertSee(SubmissionConflicts::DECLARED);
        }
        $this->assertDatabaseCount('submission_decisions', 0);
        $this->assertFalse((bool) $this->submission->fresh()->editor_conflict);

        // Somebody else still decides.
        $this->flushSession();
        $this->actingAs(User::factory()->withRoles(Role::FinalEditor)->create())->get($page)->assertOk()->assertSee('Wombat Secret Words');
    }

    /** "Let the final editor decide again" is meant for the editor who set the mark, never for a reviewer who handed back. */
    public function test_letting_the_final_editor_decide_again_does_not_bring_back_a_reviewer_with_a_conflict(): void
    {
        $page = '/admin/conference/ernc28/submissions/'.$this->submission->id;
        $this->reviewer->roles()->create(['role' => Role::FinalEditor]);
        $this->actingAs($this->reviewer->fresh())->post($this->url())->assertRedirect();
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        $decisions = app(FinalDecision::class);
        $this->assertTrue($decisions->declareConflict($this->submission->fresh(), $editor));

        $this->assertTrue($decisions->clearConflict($this->submission->fresh(), User::factory()->withRoles(Role::Admin)->create()));

        $this->assertFalse(SubmissionConflicts::declared($editor, $this->submission));
        $this->assertTrue(SubmissionConflicts::declared($this->reviewer, $this->submission));
        $this->flushSession();
        $this->actingAs($this->reviewer->fresh())->get($page)->assertForbidden();
    }

    /** An editor with an open review hands it back by declaring the conflict. The admin is told that this editor stays out. */
    public function test_the_admin_is_told_when_no_final_editor_can_come_back(): void
    {
        $this->reviewer->roles()->create(['role' => Role::FinalEditor]);
        $this->assertTrue(app(FinalDecision::class)->declareConflict($this->submission->fresh(), $this->reviewer->fresh()));

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->delete('/admin/conference/ernc28/submissions/'.$this->submission->id.'/editor-conflict')
            ->assertSessionHas('status', 'The final editor handed back a review of this submission because of a conflict, so an admin or another final editor decides.');
        $this->assertTrue(SubmissionConflicts::declared($this->reviewer, $this->submission));
    }

    public function test_reviews_handed_back_before_the_update_count_too(): void
    {
        $this->row->forceFill(['status' => 'conflict'])->save();
        $ended = User::factory()->withRoles(Role::Reviewer)->create(['membership_ended_at' => now()]);
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $ended->id, 'status' => 'conflict']);
        $migration = require database_path('migrations/2027_02_11_100000_add_reviewer_conflicts_to_submission_editor_conflicts.php');

        $migration->up();
        $migration->up();

        $this->assertDatabaseCount('submission_editor_conflicts', 1);
        $this->assertTrue(SubmissionConflicts::declared($this->reviewer, $this->submission));
    }

    public function test_handed_back_reviewer_is_never_offered_again(): void
    {
        $this->assertFalse(SubmissionConflicts::reviewerPool($this->submission)->whereKey($this->reviewer->id)->exists());

        $this->actingAs($this->reviewer)->post($this->url())->assertRedirect();

        $this->assertFalse(SubmissionConflicts::reviewerPool($this->submission)->whereKey($this->reviewer->id)->exists());
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $other = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Nora', 'last_name' => 'Otherperson']);
        $page = $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$this->submission->id)->assertOk();
        $page->assertSee('Nora Otherperson')->assertDontSee('value="'.$this->reviewer->id.'"', false);

        // Choosing the person by a forged id is refused as for any wrong choice.
        $this->actingAs($team)->post('/admin/conference/ernc28/submissions/'.$this->submission->id.'/reviewers', ['reviewers' => [(string) $this->reviewer->id]])
            ->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_place_counts_as_free_and_team_page_says_handed_back(): void
    {
        $other = User::factory()->withRoles(Role::Reviewer)->create();
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $other->id]);
        User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Nora', 'last_name' => 'Candidate']);
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$this->submission->id)->assertDontSee('Choose one more member');

        $this->actingAs($this->reviewer)->post($this->url())->assertRedirect();

        $this->actingAs($team)->get('/admin/conference/ernc28/submissions/'.$this->submission->id)
            ->assertSee($this->reviewer->full_name.' handed this review back: conflict of interest.')->assertSee('Choose one more member');
    }

    public function test_finished_review_can_be_handed_back_while_open(): void
    {
        $this->actingAs($this->reviewer)->put($this->url(''), ['recommendation' => 'accept', 'comments' => 'Quokka words'])->assertSessionHasNoErrors();
        $this->assertSame('done', $this->row->fresh()->status);

        $this->actingAs($this->reviewer)->post($this->url())->assertRedirect(route('admin.conference.reviews.index'));

        $this->assertSame('conflict', $this->row->fresh()->status);
        $this->assertNull($this->row->fresh()->comments);
        $this->assertSame([ContentLog::REVIEWED, ContentLog::CONFLICT], ContentLog::orderBy('id')->pluck('action')->all());
    }

    public function test_hand_back_after_closed_is_refused(): void
    {
        $this->row->forceFill(['status' => 'done', 'recommendation' => 'accept', 'comments' => 'Kept words', 'completed_at' => now()])->save();

        foreach ([Submission::REVISING, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED] as $status) {
            $this->submission->forceFill(['status' => $status])->save();

            $this->actingAs($this->reviewer)->post($this->url())
                ->assertRedirect(route('admin.conference.reviews.show', $this->row))
                ->assertSessionHasErrors(['review' => 'The final editor has decided. Your review can no longer be changed.']);
            $this->actingAs($this->reviewer)->get($this->url())->assertOk()
                ->assertSee('The final editor has decided. Your review can no longer be changed.')->assertDontSee('Hand back the review');

            $this->assertSame(['done', 'Kept words'], [$this->row->fresh()->status, $this->row->fresh()->comments]);
        }
        $this->assertSame(0, ContentLog::count());
    }

    public function test_second_hand_back_answers_404(): void
    {
        $this->actingAs($this->reviewer)->post($this->url())->assertRedirect();
        $this->actingAs($this->reviewer)->post($this->url())->assertNotFound();
        $this->actingAs($this->reviewer)->get($this->url())->assertNotFound();

        $this->assertSame(1, ContentLog::count());
    }

    public function test_the_link_to_the_confirmation_is_on_the_form(): void
    {
        $this->actingAs($this->reviewer)->get('/admin/conference/reviews/'.$this->row->id)->assertOk()
            ->assertSee('I cannot review this: conflict of interest')->assertSee('href="'.route('admin.conference.reviews.conflict', $this->row).'"', false);
    }

    /** The team took the review away after the page was read: nothing is written, and the page answers 404. */
    public function test_a_review_taken_away_in_the_meantime_is_refused_inside_the_lock(): void
    {
        $gone = $this->row->fresh();
        $this->row->delete();

        foreach ([fn () => app(OwnReview::class)->save($gone, $this->reviewer, 'accept', 'An invented comment.'), fn () => app(OwnReview::class)->handBack($gone, $this->reviewer)] as $write) {
            try {
                $write();
                $this->fail('A review that is gone was written.');
            } catch (ReviewerAssignmentException $e) {
                $this->assertTrue($e->missing);
            }
        }
        $this->assertSame(0, SubmissionReview::count());
        $this->assertSame(0, ContentLog::count());
    }
}
