<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R5-08: the table and the page of a submission, filled with real review rows. Time is pinned. */
class ConferenceSubmissionReviewsTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    private function submission(string $title): Submission
    {
        return Submission::factory()->create(['conference_id' => $this->conference->id, 'title' => $title]);
    }

    private function reviewer(string $first = 'Rita', string $last = 'Reviewer'): User
    {
        return User::factory()->withRoles(Role::Reviewer)->create(['first_name' => $first, 'last_name' => $last]);
    }

    private function row(Submission $submission, string $state, ?User $reviewer = null, string $recommendation = 'accept'): SubmissionReview
    {
        $factory = SubmissionReview::factory()->{$state}($state === 'done' ? $recommendation : null);

        return $factory->create(['submission_id' => $submission->id, 'reviewer_id' => ($reviewer ?? $this->reviewer())->id]);
    }

    private function list(string $query = ''): TestResponse
    {
        return $this->actingAs($this->team)->get('/admin/conference/ernc28/submissions'.$query)->assertOk();
    }

    private function page(Submission $submission, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->team)->get('/admin/conference/ernc28/submissions/'.$submission->id)->assertOk();
    }

    /** The cells of the two columns for one title. */
    private function cells(string $html, string $title): array
    {
        $this->assertSame(1, preg_match('/<tr>(?:(?!<\/tr>).)*'.preg_quote($title, '/').'(?:(?!<\/tr>).)*<\/tr>/s', $html, $row), 'No row for '.$title);
        preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row[0], $cells);

        return array_map(fn (string $cell) => trim(strip_tags($cell)), $cells[1]);
    }

    public function test_the_table_shows_the_true_counts_and_status(): void
    {
        $this->submission('Title none');
        $oneOpen = $this->submission('Title one open');
        $this->row($oneOpen, 'open');
        $mixed = $this->submission('Title mixed');
        $this->row($mixed, 'open');
        $this->row($mixed, 'done');
        $two = $this->submission('Title two done');
        $this->row($two, 'done');
        $this->row($two, 'done', null, 'reject');
        $conflict = $this->submission('Title conflict only');
        $this->row($conflict, 'conflict');
        $stale = $this->submission('Title stale');
        $gone = $this->reviewer();
        $this->row($stale, 'open', $gone);
        $gone->roles()->delete();
        $left = $this->submission('Title left');
        SubmissionReview::factory()->create(['submission_id' => $left->id, 'reviewer_id' => null]);

        $html = $this->list()->getContent();

        $this->assertSame(['None yet', 'Received'], array_slice($this->cells($html, 'Title none'), 3, 2));
        $this->assertSame(['0 of 1 done', 'In review'], array_slice($this->cells($html, 'Title one open'), 3, 2));
        $this->assertSame(['1 of 2 done', 'In review'], array_slice($this->cells($html, 'Title mixed'), 3, 2));
        $this->assertSame(['2 of 2 done', 'Reviews complete'], array_slice($this->cells($html, 'Title two done'), 3, 2));
        $this->assertSame(['None yet', 'Received'], array_slice($this->cells($html, 'Title conflict only'), 3, 2));
        $this->assertSame(['None yet', 'Received'], array_slice($this->cells($html, 'Title stale'), 3, 2));
        $this->assertSame(['None yet', 'Received'], array_slice($this->cells($html, 'Title left'), 3, 2));
    }

    public function test_the_status_filter_works_with_real_rows(): void
    {
        $this->submission('Title received');
        $inReview = $this->submission('Title in review');
        $this->row($inReview, 'open');
        $complete = $this->submission('Title complete');
        $this->row($complete, 'done');

        $this->list('?status=in-review')->assertSee('Title in review')->assertDontSee('Title received')->assertDontSee('Title complete');
        $this->list('?status=complete')->assertSee('Title complete')->assertDontSee('Title in review')->assertDontSee('Title received');
        $this->list('?status=received')->assertSee('Title received')->assertDontSee('Title in review')->assertDontSee('Title complete');
    }

    public function test_the_page_shows_asked_done_conflict_and_left_rows_with_the_mockup_wording(): void
    {
        $submission = $this->submission('Title wording');
        $this->row($submission, 'open', $this->reviewer('Ola', 'Open'));
        $done = $this->row($submission, 'done', $this->reviewer('Dora', 'Done'), 'revise');
        $done->forceFill(['comments' => "First paragraph.\n\nSecond paragraph."])->save();

        $page = $this->page($submission);
        $page->assertSee('Ola Open has been asked. The review is open.')
            ->assertSee('Dora Done')->assertSee('recommends: Acceptance subject to revisions')
            ->assertSee('First paragraph.')->assertSee('Second paragraph.')
            ->assertSeeInOrder(['Ola Open has been asked.', 'Dora Done'])
            ->assertSee('id="reviews"', false)->assertSee('1. Reviews');

        $other = $this->submission('Title other');
        $this->row($other, 'conflict', $this->reviewer('Cora', 'Conflict'));
        $this->row($other, 'done', $this->reviewer('Ewa', 'Elder'), 'reject');
        $this->page($other)->assertSee('Cora Conflict handed this review back: conflict of interest.')->assertSee('recommends: Rejection');

        $left = $this->submission('Title left');
        SubmissionReview::factory()->create(['submission_id' => $left->id, 'reviewer_id' => null]);
        $this->page($left)->assertSee('The reviewer left: choose another.');
    }

    public function test_a_team_member_who_is_also_a_reviewer_sees_both_reviews(): void
    {
        $submission = $this->submission('Title both');
        $both = User::factory()->withRoles(Role::ConferenceTeam, Role::Reviewer)->create(['first_name' => 'Tamsin', 'last_name' => 'Both']);
        $mine = $this->row($submission, 'done', $both);
        $mine->forceFill(['comments' => 'My own invented comment.'])->save();
        $theirs = $this->row($submission, 'done', $this->reviewer('Omar', 'Other'));
        $theirs->forceFill(['comments' => 'The other invented comment.'])->save();

        $this->page($submission, $both)->assertSee('My own invented comment.')->assertSee('The other invented comment.')->assertSee('Omar Other');

        $editor = User::factory()->withRoles(Role::FinalEditor, Role::Reviewer)->create();
        $this->row($submission, 'open', $editor);
        $this->page($submission, $editor)->assertSee('My own invented comment.')->assertSee('The other invented comment.');
    }

    public function test_comments_with_script_show_as_text(): void
    {
        $submission = $this->submission('Title script');
        $row = $this->row($submission, 'done', $this->reviewer('Skip', 'Script'));
        $row->forceFill(['comments' => '<script>alert("x")</script> and <b>bold</b>'])->save();

        $this->page($submission)->assertDontSee('<script>alert', false)->assertDontSee('<b>bold</b>', false)
            ->assertSee('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', false);
    }

    public function test_a_name_with_markup_shows_as_text(): void
    {
        $submission = $this->submission('Title name');
        $this->row($submission, 'open', $this->reviewer('<i>Ina</i>', 'Italic'));
        $this->reviewer('<u>Uli</u>', 'Under');

        $this->page($submission)->assertDontSee('<i>Ina</i>', false)->assertDontSee('<u>Uli</u>', false);
    }

    public function test_a_done_review_of_an_ended_member_shows_reviewer_n(): void
    {
        $submission = $this->submission('Title ended');
        $this->row($submission, 'conflict', $this->reviewer('Cora', 'Conflict'));
        $first = $this->row($submission, 'done', $this->reviewer('Fred', 'First'));
        $second = $this->row($submission, 'done', $this->reviewer('Sven', 'Second'), 'reject');
        $first->forceFill(['reviewer_id' => null, 'comments' => 'Words of the first.'])->save();
        $second->forceFill(['reviewer_id' => null])->save();

        $page = $this->page($submission);
        $page->assertSee('Reviewer 1')->assertSee('recommends: Acceptance')->assertSee('Reviewer 2')->assertSee('recommends: Rejection')->assertSee('Words of the first.');
        $page->assertDontSee('Fred First')->assertDontSee('Sven Second');
        $this->list()->assertSee('2 of 2 done')->assertSee('Reviews complete');
    }

    public function test_the_own_row_still_shows_no_reviewers(): void
    {
        $own = Submission::factory()->forUser($this->team)->create(['conference_id' => $this->conference->id, 'title' => 'Title own secret']);
        $this->row($own, 'done', $this->reviewer('Hidden', 'Person'));

        $this->list()->assertSee('Your own submission')->assertDontSee('Title own secret')->assertDontSee('Hidden Person')->assertDontSee('1 of 1 done');
        $this->actingAs($this->team)->get('/admin/conference/ernc28/submissions/'.$own->id)->assertForbidden();
    }

    public function test_the_page_reads_no_e_mail_address_of_a_reviewer(): void
    {
        $submission = $this->submission('Title mail');
        $person = $this->reviewer('Mila', 'Mailless');
        $this->row($submission, 'open', $person);
        $this->reviewer('Pool', 'Member');

        $html = $this->page($submission)->assertDontSee($person->email)->getContent();

        // R5-13: the only address on the page is the author's, inside the contact form of the conference team.
        $this->assertSame(1, substr_count($html, '@example'));
        $this->assertStringContainsString('name="email" type="email"', $html);
    }

    public function test_the_table_with_many_submissions_uses_a_fixed_number_of_queries(): void
    {
        foreach (range(1, 8) as $n) {
            $submission = $this->submission('Title bulk '.$n);
            $this->row($submission, 'done');
            $this->row($submission, 'open');
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->list();
        $queries = count(DB::getQueryLog());

        $this->assertLessThan(25, $queries);
    }
}
