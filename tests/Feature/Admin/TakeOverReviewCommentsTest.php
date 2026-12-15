<?php

namespace Tests\Feature\Admin;

use App\Conference\FinalDecision;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: "Take over the reviewer comments" puts the finished reviews below the typed text. It stores nothing. */
class TakeOverReviewCommentsTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
    }

    private function take(string $feedback = '', string $result = '')
    {
        return $this->actingAs($this->editor)->followingRedirects()->put($this->base().'/decision', ['do' => 'take', 'result' => $result, 'feedback' => $feedback]);
    }

    private function box(string $html): string
    {
        $this->assertSame(1, preg_match('/<textarea[^>]*name="feedback"[^>]*>(.*?)<\/textarea>/s', $html, $found));

        return html_entity_decode($found[1]);
    }

    public function test_finished_reviews_are_put_below_the_typed_text_without_names(): void
    {
        $first = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Rita', 'last_name' => 'Reviewerson']);
        SubmissionReview::factory()->done('accept')->create(['submission_id' => $this->submission->id, 'reviewer_id' => $first->id, 'comments' => "First comment line.\n\nSecond paragraph.", 'assigned_at' => now()->subDays(3)]);
        $this->finished(null, 'revise', 'Other reviewer comment.');
        $this->openReview();

        $text = $this->box($this->take('My own words', 'accept')->assertOk()->getContent());

        $this->assertSame("My own words\n\nReviewer 1: First comment line.\n\nSecond paragraph.\n\nReviewer 2: Other reviewer comment.", $text);
        $this->assertStringNotContainsString('Rita', $text);
        $this->assertStringNotContainsString('Reviewerson', $text);
        $this->assertMatchesRegularExpression('/<option value="accept"\s+selected>/', $this->take('x', 'accept')->getContent());
    }

    public function test_it_stores_nothing_and_writes_no_log_line_and_changes_no_review(): void
    {
        $row = $this->finished();
        $before = $row->fresh()->getAttributes();

        $this->take('Typed')->assertOk();

        $this->assertSame(0, SubmissionDecision::count());
        $this->assertSame(0, ContentLog::count());
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertFalse($this->submission->fresh()->editor_conflict);
    }

    public function test_the_numbers_are_those_of_section_one_and_open_rows_take_a_number_but_no_text(): void
    {
        SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submission->id, 'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id, 'assigned_at' => now()->subDays(5)]);
        $open = $this->openReview();
        $open->forceFill(['assigned_at' => now()->subDays(4)])->save();
        $this->finished(null, 'accept', 'Third row text.')->forceFill(['assigned_at' => now()->subDays(3)])->save();

        $this->assertSame('Reviewer 2: Third row text.', $this->box($this->take()->getContent()));
    }

    public function test_with_no_finished_review_it_says_so_and_keeps_the_typed_text(): void
    {
        // Round 2 has the form without a finished review of its own.
        $this->submission->forceFill(['status' => Submission::REVISED])->save();
        $this->openReview();

        $html = $this->take('Keep this typed text')->getContent();

        $this->assertStringContainsString('There is no review yet.', $html);
        $this->assertStringContainsString('Keep this typed text', $html);
    }

    public function test_a_result_that_is_too_long_is_filled_in_with_a_notice(): void
    {
        $this->finished(null, 'accept', str_repeat('w', 200));

        $html = $this->take(str_repeat('a', 3900))->getContent();

        $this->assertStringContainsString('The feedback is now longer than 4,000 characters. Shorten it before you save.', $html);
        $this->assertGreaterThan(FinalDecision::MAX_FEEDBACK, mb_strlen($this->box($html)));
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_take_over_for_the_conference_team_and_when_nothing_is_left_is_refused(): void
    {
        $this->finished();
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($team)->put($this->base().'/decision', ['do' => 'take', 'feedback' => 'x'])->assertForbidden();

        $this->submission->forceFill(['status' => Submission::ACCEPTED])->save();
        $this->take('x')->assertSee('There is nothing left to decide for this submission.');
    }

    public function test_it_is_refused_while_a_decision_is_saved(): void
    {
        $this->finished();
        $this->save()->assertSessionHasNoErrors();

        $this->take('x')->assertSee('A decision is already saved. Change it first.');
    }

    public function test_the_take_over_text_is_unit_tested_without_a_page(): void
    {
        $this->assertNull(FinalDecision::takeOver([], 'typed'));
        $done = new SubmissionReview;
        $done->forceFill(['status' => SubmissionReview::DONE, 'comments' => "  Padded  \n"]);

        $this->assertSame('Reviewer 1: Padded', FinalDecision::takeOver([$done], '   '));
    }
}
