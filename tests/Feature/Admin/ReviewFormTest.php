<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R5-09: the review form, saving and the page of a review. Time is pinned. */
class ReviewFormTest extends TestCase
{
    use RefreshDatabase;

    private Submission $submission;

    private User $reviewer;

    private SubmissionReview $row;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->submission = Submission::factory()->create([
            'conference_id' => $conference->id, 'title' => 'Zebrafish Title <script>alert(1)</script>', 'author_name' => 'Gwendolyn Marsh-Quill',
            'affiliation' => 'Thistledown Polytechnic (example)', 'coauthors' => "Hugo Brandt, Fennel University (example)\nIda Lund, Birch College (example)",
            'email' => 'gwendolyn.secret@example.org', 'unavailable_days' => ['2029-02-03'],
        ]);
        $this->reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $this->row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
    }

    private function url(): string
    {
        return '/admin/conference/reviews/'.$this->row->id;
    }

    /** @param  array<string, mixed>  $data */
    private function save(array $data = []): TestResponse
    {
        return $this->actingAs($this->reviewer)->put($this->url(), $data + ['recommendation' => 'revise', 'comments' => 'A careful invented comment.']);
    }

    private function page(): string
    {
        return $this->actingAs($this->reviewer)->get($this->url())->assertOk()->getContent();
    }

    /** R5-12 (decided by Tobi): after a revision the reviewer keeps seeing the version they reviewed, with no hint of the revision. */
    private function revised(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISED, 'revised_at' => now(), 'before_revision' => [
            'title' => $this->submission->title, 'format' => $this->submission->format, 'strand' => $this->submission->strand, 'affiliation' => $this->submission->affiliation,
            'coauthors' => $this->submission->coauthors, 'sections' => $this->submission->sections, 'reference_list' => $this->submission->reference_list,
            'keywords' => $this->submission->keywords, 'unavailable_days' => $this->submission->unavailable_days,
        ]])->save();
        $sections = $this->submission->sections;
        $sections[2]['text'] = 'The revised Quokka methods.';
        $this->submission->forceFill(['title' => 'The Revised Title', 'strand' => 'Revised strand', 'affiliation' => 'Revised Institute (example)', 'sections' => $sections, 'keywords' => 'revised, new, words'])->save();
    }

    public function test_after_a_revision_the_reviewer_sees_the_first_version_and_no_hint_of_the_revision(): void
    {
        $this->revised();

        $html = $this->page();

        $this->assertStringContainsString('An invented text for the section Methods of submission', $html);
        $this->assertStringContainsString('Thistledown Polytechnic (example)', $html);
        $this->assertStringContainsString('Zebrafish Title &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        foreach (['The revised Quokka methods.', 'The Revised Title', 'Revised Institute (example)', 'Revised strand', 'revised, new, words'] as $new) {
            $this->assertStringNotContainsString($new, $html);
        }
        $this->assertDoesNotMatchRegularExpression('/revis(ed|ion)/i', preg_replace('/Acceptance subject to revisions/', '', $html));
    }

    public function test_page_shows_abstract_with_names_and_institutions(): void
    {
        $html = $this->page();

        foreach (['Gwendolyn Marsh-Quill', 'Thistledown Polytechnic (example)', 'Hugo Brandt', 'Fennel University (example)', 'Ida Lund', $this->submission->reference, 'Your recommendation', 'Acceptance subject to revisions', 'Save the review', 'I cannot review this: conflict of interest',
            'The final editor and the conference team read them. The editor may pass them on to the authors, without your name.', 'This abstract is confidential. Do not share it, and do not use its ideas or results before it is published.', 'Your comments for the final editor'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('<title>'.$this->submission->reference.' | My reviews | Admin area', $html);
        $this->assertStringNotContainsString('<title>Zebrafish', $html);
    }

    public function test_page_holds_no_email_address_no_other_review_no_decision(): void
    {
        $other = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Zoltan', 'last_name' => 'Otherreviewer']);
        SubmissionReview::factory()->done('reject')->create(['submission_id' => $this->submission->id, 'reviewer_id' => $other->id, 'comments' => 'Foreign Quokka Opinion']);

        $html = $this->page();

        foreach (['gwendolyn.secret@example.org', 'Foreign Quokka Opinion', 'Zoltan', 'Otherreviewer', 'Not decided', 'In review', 'Reviews complete', 'Received', 'Sent to author', 'February', '2029-02-03', 'Submitted on'] as $word) {
            $this->assertStringNotContainsString($word, $html);
        }
    }

    public function test_a_closed_review_still_says_that_the_abstract_is_confidential(): void
    {
        SubmissionDecision::factory()->create(['submission_id' => $this->submission->id]);

        $html = $this->page();
        $this->assertStringContainsString('Your review can no longer be changed.', $html);
        $this->assertStringContainsString('This abstract is confidential.', $html);
        $this->assertStringNotContainsString('Save the review', $html);
    }

    public function test_the_board_conflict_rule_is_shown_by_default(): void
    {
        // Approved by the board in R5-22 (21 December 2026).
        $this->assertStringContainsString('Do not review an abstract if an author works at your institution', $this->page());
    }

    public function test_conflict_rule_sentence_shows_only_when_configured(): void
    {
        config(['ern.review.conflict_rule' => '']);
        $this->assertStringNotContainsString('Invented board rule', $this->page());
        $this->assertStringNotContainsString('Do not review an abstract', $this->page());

        config(['ern.review.conflict_rule' => 'Invented board rule: say so if you know the authors.']);
        $html = $this->page();
        $this->assertStringContainsString('Invented board rule: say so if you know the authors.', $html);
        $this->assertLessThan(strpos($html, 'Save the review'), strpos($html, 'Invented board rule'));

        config(['ern.review.conflict_rule' => '<script>alert(2)</script>']);
        $this->assertStringNotContainsString('<script>alert(2)</script>', $this->page());
    }

    public function test_title_and_comments_with_script_show_as_text(): void
    {
        $this->save(['comments' => 'Look <script>alert(3)</script> here'])->assertRedirect($this->url());

        $html = $this->page();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<script>alert(3)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(3)&lt;/script&gt;', $html);
    }

    public function test_saving_needs_a_recommendation(): void
    {
        $this->save(['recommendation' => ''])->assertRedirect($this->url())->assertSessionHasErrors(['recommendation' => 'Please choose one.']);
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_saving_needs_comments(): void
    {
        foreach (['', '   ', "\n\n"] as $empty) {
            $this->save(['comments' => $empty])->assertRedirect($this->url())->assertSessionHasErrors(['comments' => 'This field is needed.']);
        }
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_unknown_recommendation_is_refused(): void
    {
        foreach (['approve', 'ACCEPT', '1', ['accept']] as $wrong) {
            $this->save(['recommendation' => $wrong])->assertSessionHasErrors(['recommendation' => 'Please choose one.']);
        }
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_comments_of_4000_characters_pass_and_4001_are_refused(): void
    {
        $this->save(['comments' => str_repeat('ä', 4001)])->assertSessionHasErrors(['comments' => 'This is too long. Use at most 4,000 characters.']);
        $this->assertSame('open', $this->row->fresh()->status);

        // A browser sends each line break as two characters; they count as one.
        $text = str_repeat("abc\r\n", 1000);
        $this->save(['comments' => str_repeat('ä', 4000)])->assertSessionHasNoErrors();
        $this->assertSame(4000, mb_strlen((string) $this->row->fresh()->comments));
        $this->save(['comments' => $text])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString("\r", (string) $this->row->fresh()->comments);
    }

    public function test_validation_error_keeps_the_typed_comments(): void
    {
        $this->followingRedirects()->actingAs($this->reviewer)->put($this->url(), ['recommendation' => '', 'comments' => 'Kept Quokka Words'])
            ->assertOk()->assertSee('Kept Quokka Words')->assertSee('Not saved.')->assertSee('Please choose one.');
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_saving_marks_done_sets_completed_at_and_writes_one_log_line_with_ids_only(): void
    {
        $this->save(['recommendation' => 'accept', 'comments' => "  Invented Wombat Words\r\nSecond line  "])
            ->assertRedirect($this->url())->assertSessionHas('status', 'Your review is saved. You can change it until the final editor decides.');

        $row = $this->row->fresh();
        $this->assertSame('done', $row->status);
        $this->assertSame('accept', $row->recommendation);
        $this->assertSame("Invented Wombat Words\nSecond line", $row->comments);
        $this->assertTrue($row->completed_at->equalTo(now()));
        $this->assertSame($this->reviewer->id, $row->reviewer_id);

        $log = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_SUBMISSION, ContentLog::REVIEWED, $this->reviewer->id, $this->submission->id], [$log->kind, $log->action, $log->actor_id, $log->item_id]);
        $this->assertStringNotContainsString('Wombat', json_encode($log->getAttributes()));
        $this->assertStringNotContainsString('accept', json_encode($log->getAttributes()));
        $this->assertSame('Saved a review of submission '.$this->submission->id, LogLines::describe('content', $log));
    }

    public function test_a_finished_review_can_be_changed(): void
    {
        $this->save(['recommendation' => 'accept', 'comments' => 'First words'])->assertSessionHasNoErrors();
        $this->travelTo('2028-12-02 09:00:00');
        $this->save(['recommendation' => 'reject', 'comments' => 'Second words'])->assertRedirect($this->url());

        $row = $this->row->fresh();
        $this->assertSame(['done', 'reject', 'Second words'], [$row->status, $row->recommendation, $row->comments]);
        $this->assertTrue($row->completed_at->equalTo(now()));
        $this->assertSame(2, ContentLog::where('action', ContentLog::REVIEWED)->count());

        $this->actingAs($this->reviewer)->get($this->url())->assertSee('Second words')->assertDontSee('First words');
    }

    public function test_saving_after_the_submission_is_closed_is_refused_and_changes_nothing(): void
    {
        $this->save(['recommendation' => 'accept', 'comments' => 'Kept words'])->assertSessionHasNoErrors();
        $before = $this->row->fresh();
        $log = ContentLog::count();

        foreach ([Submission::REVISING, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED] as $status) {
            $this->submission->forceFill(['status' => $status])->save();

            $this->save(['recommendation' => 'reject', 'comments' => 'Changed words'])
                ->assertRedirect($this->url())->assertSessionHasErrors(['review' => 'The final editor has decided. Your review can no longer be changed.']);

            $now = $this->row->fresh();
            $this->assertSame(['done', 'accept', 'Kept words'], [$now->status, $now->recommendation, $now->comments]);
            $this->assertTrue($before->completed_at->equalTo($now->completed_at));
            $this->assertSame($log, ContentLog::count());

            $html = $this->page();
            $this->assertStringContainsString('The final editor has decided. Your review can no longer be changed.', $html);
            $this->assertStringContainsString('Kept words', $html);
            $this->assertStringContainsString('Acceptance', $html);
            $this->assertStringNotContainsString('Save the review', $html);
            $this->assertStringNotContainsString('I cannot review this', $html);
            // The board's rule names that button, so it goes with it (R5-22).
            $this->assertStringNotContainsString('Do not review an abstract', $html);
        }
    }

    public function test_saving_sends_no_email(): void
    {
        Mail::fake();

        $this->save()->assertSessionHasNoErrors();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_saving_when_the_row_was_removed_meanwhile_answers_404(): void
    {
        $this->row->delete();

        $this->save()->assertNotFound();
        $this->assertSame(0, ContentLog::count());
    }

    public function test_session_ran_out_shows_only_the_posted_comments(): void
    {
        // As on a server: the token is checked, and the one that comes back is old.
        $this->app->instance('env', 'staging');

        $page = $this->actingAs($this->reviewer)->withSession(['_token' => 'token'])
            ->put($this->url(), ['_token' => 'old', 'recommendation' => 'accept', 'comments' => 'Long Quokka <b>review</b> text']);

        $page->assertStatus(419)->assertSee('Your session ran out, so the review was not saved. Copy your comments, sign in again and paste them into the form.')
            ->assertSee('Long Quokka &lt;b&gt;review&lt;/b&gt; text', false)->assertDontSee('<b>review</b>', false)
            ->assertDontSee('Zebrafish')->assertDontSee('Gwendolyn')->assertDontSee($this->submission->reference)->assertDontSee('Thistledown');
        $this->assertSame('open', $this->row->fresh()->status);
    }

    public function test_cross_site_419_gets_the_plain_page(): void
    {
        $this->app->instance('env', 'staging');

        foreach (['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example.test'] as $header => $value) {
            $this->actingAs($this->reviewer)->withSession(['_token' => 'token'])->withHeaders([$header => $value])
                ->put($this->url(), ['_token' => 'old', 'comments' => 'Injected Quokka words'])
                ->assertStatus(419)->assertDontSee('Injected Quokka words')->assertDontSee('Your session ran out');
        }
    }
}
