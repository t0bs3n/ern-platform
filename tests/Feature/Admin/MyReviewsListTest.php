<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R5-09: the list "My reviews". Time is pinned. */
class MyReviewsListTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true, 'submission_deadline_at' => '2028-11-30 12:00:00']);
        $this->reviewer = User::factory()->withRoles(Role::Reviewer)->create();
    }

    /** @param  array<string, mixed>  $submission */
    private function row(string $state = 'open', ?User $reviewer = null, array $submission = [], ?Conference $conference = null): SubmissionReview
    {
        $made = Submission::factory()->create($submission + ['conference_id' => ($conference ?? $this->conference)->id]);

        return SubmissionReview::factory()->{$state}()->create(['submission_id' => $made->id, 'reviewer_id' => ($reviewer ?? $this->reviewer)->id]);
    }

    private function list(?User $user = null): string
    {
        return $this->actingAs($user ?? $this->reviewer)->get('/admin/conference/reviews')->assertOk()->getContent();
    }

    public function test_after_a_revision_the_list_shows_the_first_title_strand_and_no_hint(): void
    {
        $row = $this->row('done', null, ['title' => 'Quokka First Title', 'strand' => 'First strand']);
        $submission = $row->submission;
        $submission->forceFill(['status' => Submission::REVISED, 'before_revision' => ['title' => 'Quokka First Title', 'format' => 'talk', 'strand' => 'First strand', 'affiliation' => 'A (example)', 'coauthors' => null,
            'sections' => [], 'reference_list' => null, 'keywords' => 'a, b, c', 'unavailable_days' => null]])->save();
        $submission->forceFill(['title' => 'Wombat Revised Title', 'strand' => 'Revised strand'])->save();

        $html = $this->list();

        $this->assertStringContainsString('Quokka First Title', $html);
        $this->assertStringContainsString('First strand', $html);
        $this->assertStringNotContainsString('Wombat Revised Title', $html);
        $this->assertStringNotContainsString('Revised strand', $html);
        $this->assertStringNotContainsString('Revised', $html);
        $this->assertStringContainsString('Closed', $html);
    }

    public function test_lists_only_own_open_and_done_rows(): void
    {
        $mine = $this->row('open', null, ['title' => 'Quokka Open Title']);
        $done = $this->row('done', null, ['title' => 'Quokka Done Title']);
        $other = $this->row('open', User::factory()->withRoles(Role::Reviewer)->create(), ['title' => 'Wombat Foreign Title']);

        $html = $this->list();

        $this->assertStringContainsString('Quokka Open Title', $html);
        $this->assertStringContainsString('Quokka Done Title', $html);
        $this->assertStringNotContainsString('Wombat Foreign Title', $html);
        $this->assertStringContainsString('href="'.route('admin.conference.reviews.show', $mine).'"', $html);
        $this->assertStringContainsString('href="'.route('admin.conference.reviews.show', $done).'"', $html);
        $this->assertStringNotContainsString(route('admin.conference.reviews.show', $other), $html);
    }

    public function test_leaves_out_handed_back_rows(): void
    {
        $this->row('conflict', null, ['title' => 'Handed Back Title']);

        $html = $this->list();

        $this->assertStringNotContainsString('Handed Back Title', $html);
        $this->assertStringContainsString('You have no reviews yet.', $html);
    }

    public function test_shows_open_done_and_closed(): void
    {
        $this->row('open', null, ['title' => 'Alpha Open Title', 'reference' => 'ERNC28-001']);
        $this->row('done', null, ['title' => 'Beta Done Title', 'reference' => 'ERNC28-002']);
        $this->row('done', null, ['title' => 'Gamma Closed Title', 'reference' => 'ERNC28-003', 'status' => Submission::ACCEPTED]);

        $html = $this->list();

        $this->assertMatchesRegularExpression('/Alpha Open Title.*?<td>Open<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/Beta Done Title.*?<td>Done<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/Gamma Closed Title.*?<td>Closed<\/td>/s', $html);
    }

    public function test_leaves_out_unfinished_rows_of_closed_submissions(): void
    {
        foreach ([Submission::REVISING, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED] as $status) {
            $this->row('open', null, ['title' => 'Closed '.$status.' Title', 'status' => $status]);
        }

        $html = $this->list();

        foreach ([Submission::REVISING, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED] as $status) {
            $this->assertStringNotContainsString('Closed '.$status.' Title', $html);
        }
        $this->assertStringContainsString('You have no reviews yet.', $html);
    }

    public function test_orders_by_newest_deadline(): void
    {
        $newer = Conference::factory()->upcoming()->create(['slug' => 'ernc29', 'name' => 'ERNC29', 'submission_deadline_at' => '2029-11-30 12:00:00']);
        $this->row('open', null, ['title' => 'Old Conference Second', 'reference' => 'ERNC28-010']);
        $this->row('open', null, ['title' => 'Old Conference First', 'reference' => 'ERNC28-002']);
        $this->row('open', null, ['title' => 'New Conference Row', 'reference' => 'ERNC29-001'], $newer);

        $html = $this->list();

        $this->assertLessThan(strpos($html, 'Old Conference First'), strpos($html, 'New Conference Row'));
        $this->assertLessThan(strpos($html, 'Old Conference Second'), strpos($html, 'Old Conference First'));
    }

    public function test_holds_no_email_address_no_other_reviewer_no_internal_status(): void
    {
        $row = $this->row('open', null, ['email' => 'secret.author@example.org', 'author_name' => 'Hidden Authorname']);
        $other = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Zoltan', 'last_name' => 'Otherreviewer']);
        SubmissionReview::factory()->done()->create(['submission_id' => $row->submission_id, 'reviewer_id' => $other->id]);

        $html = $this->list();

        foreach (['secret.author@example.org', 'Zoltan', 'Otherreviewer', 'In review', 'Reviews complete', 'Received', 'Not decided', 'An invented comment'] as $word) {
            $this->assertStringNotContainsString($word, $html);
        }
    }

    public function test_own_submission_row_shows_reference_only(): void
    {
        $row = $this->row('open', null, ['title' => 'My Own Secret Title', 'email' => $this->reviewer->email]);

        $html = $this->list();

        $this->assertStringContainsString($row->submission->reference, $html);
        $this->assertStringContainsString('Your own submission', $html);
        $this->assertStringNotContainsString('My Own Secret Title', $html);
        $this->assertStringNotContainsString(route('admin.conference.reviews.show', $row), $html);
    }

    public function test_empty_list_wording(): void
    {
        $this->assertStringContainsString('You have no reviews yet.', $this->list());
    }

    public function test_query_count_is_bounded(): void
    {
        $this->row();
        $this->actingAs($this->reviewer);
        $this->get('/admin/conference/reviews')->assertOk();
        DB::enableQueryLog();
        $this->get('/admin/conference/reviews')->assertOk();
        $few = count(DB::getQueryLog());

        for ($i = 0; $i < 6; $i++) {
            $this->row($i % 2 === 0 ? 'open' : 'done', null, [], Conference::factory()->upcoming()->create());
        }
        DB::flushQueryLog();
        $this->get('/admin/conference/reviews')->assertOk();

        $this->assertSame($few, count(DB::getQueryLog()));
    }
}
