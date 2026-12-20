<?php

namespace Tests\Feature\Members;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/** R5-16: the submissions and the reviews written, in "Download my data". The clock stands at 1 April 2027. Invented data only. */
class SubmissionDataDownloadTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
    }

    /** @return array<string, mixed> */
    private function download(User $member): array
    {
        return $this->actingAs($member)->get('/members/profile/data')->assertOk()->json();
    }

    public function test_the_submissions_part_lists_the_full_text_and_the_drafts(): void
    {
        $member = $this->member();
        [$submitted] = $this->makeRevising(['title' => 'My submitted invented title', 'submitted_at' => '2027-03-02 10:00:00', 'coauthors' => 'Bo Beispiel, Other University (example)'], $member, decisionDue: null, status: Submission::SUBMITTED);
        $this->makeDraft(['title' => 'My invented draft', 'draft_saved_at' => '2027-03-30 08:00:00'], $member);

        $data = $this->download($member);

        $this->assertCount(2, $data['submissions']);
        $one = $data['submissions'][0];
        $this->assertSame(['conference', 'reference', 'status', 'title', 'format', 'strand', 'name', 'email', 'university_or_organization', 'co_authors', 'sections', 'references', 'keywords', 'days_you_cannot_present', 'registration_promised', 'co_authors_agreed', 'draft_saved_at', 'submitted_at', 'revised_at', 'first_version', 'decisions'], array_keys($one));
        $this->assertSame(['EXNEXT', $submitted->reference, 'In review', 'My submitted invented title', 'Poster', 'Technology'], [$one['conference'], $one['reference'], $one['status'], $one['title'], $one['format'], $one['strand']]);
        $this->assertSame([$member->full_name, $member->email, 'First University (example)', 'Bo Beispiel, Other University (example)'], [$one['name'], $one['email'], $one['university_or_organization'], $one['co_authors']]);
        $this->assertCount(6, $one['sections']);
        $this->assertSame(['heading' => 'Introduction', 'text' => 'The first text of Introduction.'], $one['sections'][0]);
        $this->assertSame('2027-03-02T10:00:00Z', $one['submitted_at']);
        $this->assertNull($one['first_version']);
        $this->assertSame([], $one['decisions']);
        $draft = $data['submissions'][1];
        $this->assertSame(['Draft', 'My invented draft', null, '2027-03-30T08:00:00Z'], [$draft['status'], $draft['title'], $draft['reference'], $draft['draft_saved_at']]);
    }

    public function test_only_sent_decisions_with_their_feedback_are_in_it_and_the_first_version_after_a_revision(): void
    {
        $member = $this->member();
        [$row, $token] = $this->makeRevising(user: $member);
        $this->postMine($member, $row, $this->revisionFields(['sub_title' => 'The revised title in the download']), 'revision-submit')->assertOk();
        SubmissionDecision::factory()->result(SubmissionDecision::ACCEPT, 2)->create(['submission_id' => $row->id, 'feedback' => 'An UNSENT second-round feedback.']);

        $one = $this->download($member)['submissions'][0];

        $this->assertSame('Revision received', $one['status']);
        $this->assertSame('The revised title in the download', $one['title']);
        $this->assertSame($one['revised_at'], '2027-04-01T16:00:00Z');
        $this->assertStringStartsWith('The first invented title', $one['first_version']['title']);
        $this->assertSame('The first text of Introduction.', $one['first_version']['sections'][0]['text']);
        $this->assertCount(1, $one['decisions']);
        $this->assertSame(['Revisions requested', 'Please change the methods.', '2027-04-15'], [$one['decisions'][0]['decision'], $one['decisions'][0]['feedback'], $one['decisions'][0]['revisions_due_on']]);
        $this->assertStringNotContainsString('UNSENT', json_encode($one));
    }

    public function test_never_an_id_a_hash_a_review_a_reviewer_who_decided_the_internal_status_or_a_conflict(): void
    {
        $member = $this->member();
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Rhea', 'last_name' => 'Reviewerlast']);
        $editor = User::factory()->withRoles(Role::FinalEditor)->create(['first_name' => 'Edda', 'last_name' => 'Editorlast']);
        [$row, $token] = $this->makeRevising(['editor_conflict' => true], $member, status: Submission::ACCEPTED, decisionDue: null);
        SubmissionReview::factory()->done('reject')->create(['submission_id' => $row->id, 'reviewer_id' => $reviewer->id, 'comments' => 'A SECRET invented review comment.']);
        SubmissionDecision::factory()->result(SubmissionDecision::ACCEPT)->sent()->create(['submission_id' => $row->id, 'decided_by' => $editor->id, 'feedback' => 'Well done, invented.']);

        $json = $this->actingAs($member)->get('/members/profile/data')->assertOk()->getContent();
        $part = json_encode($this->download($member)['submissions']);

        $this->assertStringContainsString('Well done, invented.', $part);
        foreach (['A SECRET invented review comment.', 'Rhea', 'Reviewerlast', 'Edda', 'Editorlast', 'editor_conflict', 'decided_by', 'token', $row->token_hash, $token, 'conference_abstract', '"id"', 'reviewer', 'review_status', 'revising', 'accepted"', 'Rejection', 'abstract_made'] as $word) {
            $this->assertStringNotContainsString($word, $part, $word);
        }
        $this->assertStringNotContainsString('A SECRET invented review comment.', $json);
    }

    public function test_a_guest_submission_with_the_same_address_and_another_members_rows_are_not_included(): void
    {
        $member = $this->member(['email' => 'mira.download@example.test']);
        $this->makeDraft(['title' => 'A guest typed this address', 'email' => 'mira.download@example.test']);
        $this->makeDraft(['title' => 'Another members draft'], $this->member());
        $this->makeDraft(['title' => 'My own draft'], $member);

        $part = $this->download($member)['submissions'];

        $this->assertSame(['My own draft'], array_column($part, 'title'));
    }

    public function test_reviews_written_holds_the_own_rows_only_with_labels_and_handed_back_ones(): void
    {
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $other = User::factory()->withRoles(Role::Reviewer)->create();
        [$a] = $this->makeRevising(decisionDue: null, status: Submission::SUBMITTED);
        [$b] = $this->makeRevising(decisionDue: null, status: Submission::SUBMITTED);
        [$c] = $this->makeRevising(decisionDue: null, status: Submission::SUBMITTED);
        SubmissionReview::factory()->done('revise')->create(['submission_id' => $a->id, 'reviewer_id' => $reviewer->id, 'comments' => 'My own invented comment.', 'assigned_at' => '2027-03-20 09:00:00', 'completed_at' => '2027-03-25 09:00:00']);
        SubmissionReview::factory()->conflict()->create(['submission_id' => $b->id, 'reviewer_id' => $reviewer->id, 'assigned_at' => '2027-03-21 09:00:00']);
        SubmissionReview::factory()->open()->create(['submission_id' => $c->id, 'reviewer_id' => $reviewer->id, 'assigned_at' => '2027-03-22 09:00:00']);
        SubmissionReview::factory()->done('accept')->create(['submission_id' => $a->id, 'reviewer_id' => $other->id, 'comments' => 'The OTHER reviewers comment.']);

        $rows = $this->download($reviewer)['reviews_written'];

        $this->assertCount(3, $rows);
        $this->assertSame(['conference', 'reference', 'status', 'recommendation', 'comments', 'assigned_at', 'completed_at'], array_keys($rows[0]));
        $this->assertSame(['EXNEXT', $a->reference, 'Done', 'Acceptance subject to revisions', 'My own invented comment.', '2027-03-20T09:00:00Z', '2027-03-25T09:00:00Z'], array_values($rows[0]));
        $this->assertSame([['Handed back', null, null], ['Open', null, null]], [[$rows[1]['status'], $rows[1]['recommendation'], $rows[1]['comments']], [$rows[2]['status'], $rows[2]['recommendation'], $rows[2]['comments']]]);
        $this->assertStringNotContainsString('OTHER reviewers', json_encode($rows));
        $this->assertSame([], $this->download($this->member())['reviews_written']);
    }

    public function test_reviews_written_holds_no_title_author_or_other_review(): void
    {
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $author = $this->member(['first_name' => 'Authorfirst']);
        [$row] = $this->makeRevising(['title' => 'The reviewed invented title'], $author, decisionDue: null, status: Submission::SUBMITTED);
        SubmissionReview::factory()->done()->create(['submission_id' => $row->id, 'reviewer_id' => $reviewer->id]);

        $json = json_encode($this->download($reviewer)['reviews_written']);

        foreach (['The reviewed invented title', 'Authorfirst', $author->email, 'The first text of', 'First University', 'submission_id', 'reviewer_id'] as $word) {
            $this->assertStringNotContainsString($word, $json, $word);
        }
    }

    public function test_the_final_editors_own_decisions_are_not_in_their_download(): void
    {
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();
        [$row] = $this->makeRevising(decisionDue: null, status: Submission::ACCEPTED);
        SubmissionDecision::factory()->result(SubmissionDecision::ACCEPT)->sent()->create(['submission_id' => $row->id, 'decided_by' => $editor->id, 'feedback' => 'The editors OWN invented feedback.']);

        $data = $this->download($editor);

        $this->assertSame([], $data['submissions']);
        $this->assertSame([], $data['reviews_written']);
        $this->assertStringNotContainsString('OWN invented feedback', json_encode($data));
    }

    public function test_the_number_of_queries_is_the_same_for_one_and_five_rows(): void
    {
        $count = function (User $member): int {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->download($member);

            return $queries;
        };
        $one = User::factory()->withRoles(Role::Reviewer)->create();
        $many = User::factory()->withRoles(Role::Reviewer)->create();
        [$first] = $this->makeRevising(user: $one, decisionDue: null, status: Submission::SUBMITTED);
        SubmissionReview::factory()->done()->create(['submission_id' => $first->id, 'reviewer_id' => $one->id]);
        foreach (range(1, 5) as $i) {
            $conference = Conference::factory()->upcoming()->create(['name' => 'EX'.$i, 'slug' => 'ex'.$i]);
            [$row] = $this->makeRevising(['conference_id' => $conference->id, 'reference' => 'EX'.$i.'-001'], $many, decisionDue: null, status: Submission::ACCEPTED);
            SubmissionDecision::factory()->result(SubmissionDecision::ACCEPT)->sent()->create(['submission_id' => $row->id]);
            SubmissionReview::factory()->done()->create(['submission_id' => $row->id, 'reviewer_id' => $many->id]);
        }

        $this->assertSame($count($one), $count($many));
        $this->assertCount(5, $this->download($many)['submissions']);
    }
}
