<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R5-10: a saved decision that was not sent changes nothing on the author's page. */
class SubmissionDecisionAuthorPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_saved_unsent_decision_keeps_in_review_and_shows_no_feedback(): void
    {
        $this->travelTo('2028-12-01 12:00:00');
        $conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true, 'revisions_due_on' => '2029-01-15']);
        $token = str_pad('1', 48, 'k', STR_PAD_LEFT);
        $submission = Submission::factory()->create(['conference_id' => $conference->id, 'token_hash' => hash('sha256', $token)]);

        foreach (['accept', 'revise', 'reject'] as $result) {
            $row = SubmissionDecision::factory()->result($result)->create(['submission_id' => $submission->id, 'feedback' => 'Hidden Quokka feedback.']);

            $this->get('/submissions/'.$token)->assertOk()->assertSee('<strong>In review</strong>', false)
                ->assertDontSee('Hidden Quokka feedback.')->assertDontSee('Congratulations')->assertDontSee('We are sorry')->assertDontSee('is due on');
            $row->delete();
        }
    }
}
