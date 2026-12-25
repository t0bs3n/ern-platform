<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-11: the editor's feedback on the author's page, only from a SENT decision and only in the states that follow one. */
class SubmissionFeedbackOnAuthorPageTest extends TestCase
{
    use RefreshDatabase;

    private Submission $submission;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true, 'revisions_due_on' => '2029-01-15']);
        $this->token = str_pad('7', 48, 'q', STR_PAD_LEFT);
        $this->submission = Submission::factory()->create(['conference_id' => $conference->id, 'token_hash' => hash('sha256', $this->token)]);
    }

    private function page(): string
    {
        return $this->get('/submissions/'.$this->token)->assertOk()->getContent();
    }

    private function decision(string $result, string $feedback, int $round = 1, bool $sent = true): SubmissionDecision
    {
        $row = SubmissionDecision::factory()->result($result, $round)->create(['submission_id' => $this->submission->id, 'feedback' => $feedback]);
        if ($sent) {
            $row->forceFill(['sent_at' => now()])->save();
        }

        return $row;
    }

    /** @return array<string, array{string, string, string}> */
    public static function states(): array
    {
        return [
            'accepted' => [Submission::ACCEPTED, 'accept', 'Accepted'],
            'revising' => [Submission::REVISING, 'revise', 'Revisions requested'],
            'rejected' => [Submission::REJECTED, 'reject', 'Not accepted'],
        ];
    }

    #[DataProvider('states')]
    public function test_the_feedback_shows_after_sending_in_the_states_that_follow_a_decision(string $status, string $result, string $word): void
    {
        $this->submission->forceFill(['status' => $status])->save();
        $this->decision($result, 'Sent Okapi feedback.');

        $html = $this->page();

        $this->assertStringContainsString('<strong>'.$word.'</strong>', $html);
        $this->assertStringContainsString('Feedback from the editor', $html);
        $this->assertStringContainsString('Sent Okapi feedback.', $html);
    }

    public function test_a_saved_unsent_decision_shows_in_review_and_no_feedback(): void
    {
        $this->decision('accept', 'Unsent Okapi feedback.', 1, false);

        $html = $this->page();

        $this->assertStringContainsString('<strong>In review</strong>', $html);
        $this->assertStringNotContainsString('Unsent Okapi feedback.', $html);
        $this->assertStringNotContainsString('Feedback from the editor', $html);
    }

    public function test_in_review_and_revision_received_hide_feedback_that_exists(): void
    {
        $this->decision('revise', 'Existing Okapi feedback.');

        foreach ([[Submission::SUBMITTED, 'In review'], [Submission::REVISED, 'Revision received']] as [$status, $word]) {
            $this->submission->forceFill(['status' => $status])->save();
            $html = $this->page();
            $this->assertStringContainsString('<strong>'.$word.'</strong>', $html);
            $this->assertStringNotContainsString('Existing Okapi feedback.', $html);
            $this->assertStringNotContainsString('Feedback from the editor', $html);
        }
    }

    public function test_the_newest_sent_round_wins_and_an_unsent_newer_one_never_shows(): void
    {
        $this->submission->forceFill(['status' => Submission::ACCEPTED])->save();
        $this->decision('revise', 'Round one Okapi feedback.');
        $second = $this->decision('accept', 'Round two Okapi feedback.', 2);

        $html = $this->page();
        $this->assertStringContainsString('Round two Okapi feedback.', $html);
        $this->assertStringNotContainsString('Round one Okapi feedback.', $html);

        // The second row was not sent after all: the first one is the newest sent decision.
        $second->forceFill(['sent_at' => null])->saveQuietly();
        $html = $this->page();
        $this->assertStringContainsString('Round one Okapi feedback.', $html);
        $this->assertStringNotContainsString('Round two Okapi feedback.', $html);
    }

    public function test_feedback_is_text_in_paragraphs(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISING])->save();
        $this->decision('revise', "First <script>alert(1)</script> paragraph.\n\nSecond paragraph\nsame paragraph, next line.");

        $html = $this->page();

        $this->assertStringContainsString('First &lt;script&gt;alert(1)&lt;/script&gt; paragraph.', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('<p style="margin:0 0 0">First', $html);
        $this->assertStringContainsString('<p style="margin:.5rem 0 0">Second paragraph<br>same paragraph, next line.</p>', $html);
    }

    public function test_no_feedback_means_no_heading(): void
    {
        $this->submission->forceFill(['status' => Submission::REJECTED])->save();
        SubmissionDecision::factory()->result('reject')->sent()->create(['submission_id' => $this->submission->id, 'feedback' => null]);

        $html = $this->page();

        $this->assertStringContainsString('<strong>Not accepted</strong>', $html);
        $this->assertStringNotContainsString('Feedback from the editor', $html);
    }

    public function test_the_page_asks_for_the_decision_text_with_one_query_and_loads_no_review(): void
    {
        $this->submission->forceFill(['status' => Submission::ACCEPTED])->save();
        $this->decision('accept', 'Okapi.');

        \DB::enableQueryLog();
        $this->page();
        $tables = collect(\DB::getQueryLog())->pluck('query')->implode(' ');
        \DB::disableQueryLog();

        $this->assertSame(1, preg_match_all('/from [`"]submission_decisions[`"]/', $tables));
        $this->assertStringNotContainsString('submission_reviews', $tables);
    }

    /** R1-83: the feedback for somebody else, sent later and in a later round, never shows on this page. */
    public function test_the_feedback_of_another_submission_never_shows(): void
    {
        $this->submission->forceFill(['status' => Submission::REJECTED])->save();
        $this->decision('reject', 'My own Okapi feedback.');
        $other = Submission::factory()->create(['conference_id' => $this->submission->conference_id, 'status' => Submission::REJECTED]);
        SubmissionDecision::factory()->result('reject', 2)->create(['submission_id' => $other->id, 'feedback' => 'Feedback for somebody else.'])->forceFill(['sent_at' => now()])->save();

        $html = $this->page();

        $this->assertStringContainsString('My own Okapi feedback.', $html);
        $this->assertStringNotContainsString('Feedback for somebody else.', $html);
    }
}
