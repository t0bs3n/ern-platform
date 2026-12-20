<?php

namespace Tests\Feature\Conference;

use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/** R5-16: what the member sees on `/submissions/mine/{id}`: the page of the private link, without the link. Invented data only. */
class MySubmissionPageTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    private function page(User $member, Submission $row)
    {
        return $this->actingAs($member)->get('/submissions/mine/'.$row->id);
    }

    public function test_each_state_shows_its_notice_like_the_private_link(): void
    {
        $member = $this->member();
        $cases = [
            [Submission::SUBMITTED, 'The Scientific Committee is reading your abstract.', null],
            [Submission::REVISING, 'Your abstract is accepted if you make the changes below.', 'Revise the abstract'],
            [Submission::REVISED, 'Thank you. The editor checks the revised abstract.', null],
            [Submission::ACCEPTED, 'Congratulations. Your abstract is part of the EXNEXT program.', null],
            [Submission::REJECTED, 'We are sorry. Your abstract could not be accepted this time.', null],
        ];
        foreach ($cases as [$status, $sentence, $button]) {
            [$row, $token] = $this->makeRevising(['title' => 'Title of '.$status], $member, status: $status);
            $mine = $this->page($member, $row)->assertOk()->assertSee('Title of '.$status)->assertSee($sentence)->assertSee('Reference number '.$row->reference);
            $link = $this->get('/submissions/'.$token)->assertOk();
            if ($button !== null) {
                $mine->assertSee($button);
            }
            // The same card as on the private link (apart from the form token and the aside).
            $this->assertSame($this->card($link->getContent()), $this->card($mine->getContent()), $status);
        }
    }

    private function card(string $html): string
    {
        preg_match('#<div class="x-stack">.*?</ol>#s', $html, $found);

        return (string) preg_replace('/name="_token" value="[^"]*"/', '', $found[0] ?? '');
    }

    public function test_the_feedback_shows_only_after_it_was_sent_and_an_unsent_decision_shows_in_review(): void
    {
        $member = $this->member();
        [$sent] = $this->makeRevising(user: $member, status: Submission::ACCEPTED, decisionDue: null);
        SubmissionDecision::factory()->result(SubmissionDecision::ACCEPT)->sent()->create(['submission_id' => $sent->id, 'feedback' => 'A SENT invented feedback.']);
        [$unsent] = $this->makeRevising(user: $member, status: Submission::SUBMITTED, decisionDue: null);
        SubmissionDecision::factory()->result(SubmissionDecision::REJECT)->create(['submission_id' => $unsent->id, 'feedback' => 'An UNSENT invented feedback.']);

        $this->page($member, $sent)->assertSee('A SENT invented feedback.')->assertSee('Feedback from the editor');
        $this->page($member, $unsent)->assertDontSee('An UNSENT invented feedback.')->assertDontSee('Feedback from the editor')
            ->assertSee('The Scientific Committee is reading your abstract.')->assertDontSee('Not accepted');
    }

    public function test_no_reviewer_name_comment_recommendation_or_internal_word_is_in_the_page(): void
    {
        $member = $this->member();
        [$row] = $this->makeRevising(['editor_conflict' => true], $member, status: Submission::REVISED);
        $reviewer = User::factory()->create(['first_name' => 'Rhea', 'last_name' => 'Reviewerlast']);
        SubmissionReview::factory()->done('reject')->create(['submission_id' => $row->id, 'reviewer_id' => $reviewer->id, 'comments' => 'A SECRET invented review comment.']);

        $html = $this->page($member, $row)->assertOk()->getContent();

        foreach (['Rhea', 'Reviewerlast', 'A SECRET invented review comment.', 'Rejection', 'editor_conflict', 'conflict', 'before_revision', 'The first text of Methods.', 'revising'] as $word) {
            $this->assertStringNotContainsString($word, $html, $word);
        }
    }

    public function test_the_page_holds_no_token_and_no_link_form_while_the_private_link_has_the_form(): void
    {
        $member = $this->member();
        [$row, $token] = $this->makeRevising(user: $member, status: Submission::SUBMITTED, decisionDue: null);

        $mine = $this->page($member, $row)->assertOk()->assertDontSee('Lost the link?')->getContent();
        $this->assertStringNotContainsString($token, $mine);
        $this->assertStringNotContainsString($row->token_hash, $mine);
        $this->assertStringNotContainsString('submissions/link', $mine);
        // Control: the private link's page has the form, so the test above can fail.
        $this->get('/submissions/'.$token)->assertSee('Lost the link?');

        $this->beforeDeadline();
        [$draft] = $this->makeDraft(user: $member);
        $this->page($member, $draft)->assertOk()->assertDontSee('Lost the link')->assertDontSee('Send me my link again');
    }

    public function test_a_get_changes_nothing_and_sends_nothing(): void
    {
        $this->beforeDeadline();
        $member = $this->member();
        [$row] = $this->makeDraft(user: $member);
        [$revising] = $this->makeRevising(user: $member);
        $before = [$row->fresh()->getAttributes(), $revising->fresh()->getAttributes()];

        $this->page($member, $row)->assertOk();
        $this->page($member, $revising)->assertOk();

        $this->assertSame($before, [$row->fresh()->getAttributes(), $revising->fresh()->getAttributes()]);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_three_private_link_headers_are_there(): void
    {
        $member = $this->member();
        [$row] = $this->makeRevising(user: $member, status: Submission::SUBMITTED, decisionDue: null);

        foreach ([$this->page($member, $row), $this->actingAs($member)->get('/submissions/mine/999999')] as $response) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        }
    }

    public function test_a_script_in_the_title_shows_as_text_and_the_page_has_one_h1(): void
    {
        $member = $this->member();
        [$row] = $this->makeRevising(['title' => '<script>alert(1)</script> Invented'], $member, status: Submission::SUBMITTED, decisionDue: null);

        $html = $this->page($member, $row)->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Invented', $html);
        $this->assertSame(1, preg_match_all('#<h1[ >]#', $html));
    }
}
