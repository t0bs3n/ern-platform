<?php

namespace Tests\Feature\Admin;

use App\Conference\FinalDecision;
use App\Conference\SubmissionForm;
use App\Conference\SubmissionRevision;
use App\Conference\SubmissionWindow;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/**
 * R5-12: what the conference team and the final editor see after a revision, and the second decision. Time is pinned (1 December 2028).
 * Invented data only.
 */
class SubmissionRevisionTeamTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->conference->forceFill(['submission_strands' => ['Alpha strand', 'Beta strand'], 'start_date' => '2029-03-01', 'end_date' => '2029-03-03', 'submission_word_limit' => 500])->save();
        $this->submission->forceFill([
            'status' => Submission::REVISING, 'format' => 'poster', 'strand' => 'Alpha strand', 'affiliation' => 'First Institute (example)',
            'coauthors' => 'Bo Beispiel, Other University (example)', 'keywords' => 'one, two, three', 'unavailable_days' => ['2029-03-01'],
            'sections' => array_map(fn (string $heading) => ['heading' => $heading, 'text' => 'First '.$heading.' text.'], SubmissionWindow::HEADINGS),
            'title' => 'Zebrafish Title <script>alert(1)</script>', 'reference' => 'ERNC28-001',
        ])->save();
        $this->finished();
        SubmissionDecision::factory()->result('revise')->sent()->create(['submission_id' => $this->submission->id, 'revisions_due_on' => '2029-01-15', 'feedback' => 'Please change the methods.']);
    }

    /** The revision through the code of the page: the typed values of the row, with changes, and both boxes ticked. @param  array<string, mixed>  $changes */
    private function revise(array $changes = []): void
    {
        $typed = SubmissionForm::typedOf($this->submission->fresh());
        $typed['sub_registration'] = $typed['sub_agreed'] = '1';
        $this->assertSame('revised', SubmissionRevision::submit($this->submission->fresh(), $changes + $typed)['result']);
    }

    public function test_the_page_shows_the_first_version_with_every_part_and_the_changed_parts(): void
    {
        $this->revise(['sub_title' => 'The revised title', 'sub_s2' => 'Revised methods.', 'sub_keywords' => 'one, two, four', 'sub_format' => 'talk', 'sub_strand' => 'Beta strand',
            'sub_affiliation' => 'Second Institute (example)', 'sub_coauthors' => '', 'sub_days' => ['2029-03-02']]);

        $html = $this->page();

        $this->assertStringContainsString('Revised on ', $html);
        $this->assertStringContainsString('Show the first version', $html);
        $this->assertStringContainsString('Changed in the revision: Title, Format, Strand, University or organization, Co-authors, Methods, Keywords, Days on which the authors cannot present.', $html);
        // The current abstract and the first version side by side.
        $this->assertStringContainsString('The revised title', $html);
        $this->assertStringContainsString('Revised methods.', $html);
        $this->assertStringContainsString('Zebrafish Title &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        foreach (['First Methods text.', 'First Institute (example)', 'Bo Beispiel, Other University (example)', 'one, two, three', 'Presentation, in person'] as $first) {
            $this->assertStringContainsString($first, $html);
        }
        $this->assertStringContainsString('Poster · Alpha strand', $html);
        $this->assertStringContainsString('Thursday 1 March 2029', $html);
    }

    public function test_nothing_changed_says_so(): void
    {
        $this->revise();

        $html = $this->page();

        $this->assertStringContainsString('Nothing was changed in the revision.', $html);
        $this->assertStringNotContainsString('Changed in the revision:', $html);
        $this->assertSame([], SubmissionRevision::changedParts($this->submission->fresh()));
    }

    public function test_a_submission_that_was_not_revised_has_no_such_line(): void
    {
        $html = $this->page();

        $this->assertStringNotContainsString('Changed in the revision', $html);
        $this->assertStringNotContainsString('Nothing was changed in the revision', $html);
        $this->assertStringNotContainsString('Show the first version', $html);
    }

    public function test_a_first_version_from_before_this_task_shows_the_old_parts_only(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISED, 'before_revision' => [
            'title' => 'The old first title', 'sections' => [['heading' => 'Methods', 'text' => 'Old methods.']], 'reference_list' => null, 'keywords' => 'a, b, c',
        ]])->save();

        $html = $this->page();

        $this->assertStringContainsString('The old first title', $html);
        $this->assertStringContainsString('Changed in the revision: Title, Introduction, Purpose, Methods, Results, Practical Implications, Conclusion, References, Keywords.', $html);
        $this->assertStringNotContainsString('Days on which the authors could not present', $html);
        $this->assertStringNotContainsString('Format,', $html);
    }

    public function test_the_round_two_form_has_no_revisions_requested_and_no_new_review_is_asked(): void
    {
        $this->revise(['sub_title' => 'The revised title']);
        $reviews = SubmissionReview::count();

        $html = $this->page();

        $this->assertStringContainsString('name="result"', $html);
        $this->assertStringContainsString('value="accept"', $html);
        $this->assertStringContainsString('value="reject"', $html);
        $this->assertStringNotContainsString('value="revise"', $html);
        $this->assertSame($reviews, SubmissionReview::count());
        $this->assertSame(2, FinalDecision::currentRound($this->submission->fresh()));
    }

    public function test_the_second_decision_is_saved_and_sent_like_the_first_and_the_author_page_shows_it(): void
    {
        $this->submission->forceFill(['token_hash' => hash('sha256', str_repeat('o', 48))])->save();
        $this->revise(['sub_title' => 'The revised title']);

        $this->save(null, ['result' => 'accept', 'feedback' => 'The revision answers the questions.'])->assertSessionHasNoErrors();
        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();

        $row = $this->submission->fresh();
        $this->assertSame(Submission::ACCEPTED, $row->status);
        $this->assertSame(1, count($this->transport->messages));
        $token = $this->tokenOf();
        $this->assertNotNull($token);
        $this->get('/submissions/'.$token)->assertOk()->assertSee('<strong>Accepted</strong>', false)->assertSee('The revision answers the questions.')->assertSee('The revised title');
        $this->get('/submissions/'.str_repeat('o', 48))->assertNotFound();
        $this->assertNotNull($row->firstVersion());
    }

    public function test_a_round_two_save_waits_for_the_revision_and_before_it_there_is_no_round(): void
    {
        $this->assertNull(FinalDecision::currentRound($this->submission->fresh()));
        $this->save(null, ['result' => 'accept'])->assertSessionHasErrors();
        $this->assertSame(0, SubmissionDecision::query()->where('round', 2)->count());
    }
}
