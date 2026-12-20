<?php

namespace Tests\Feature\Members;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/** R5-16: the member's own submissions in "For you" and the tile in "Your things". The clock stands at 1 March 2027, 12:00 UTC. Invented data only. */
class MemberOverviewSubmissionsTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
    }

    private function overview(User $member)
    {
        return $this->actingAs($member)->get('/members')->assertOk();
    }

    public function test_the_row_says_the_right_sentence_for_each_state(): void
    {
        $deadline = 'Abstracts are due on Tuesday 9 March 2027, 23:59 (Raleigh time).';

        $member = $this->member();
        [$draft] = $this->makeDraft(['title' => 'My invented draft title', 'draft_saved_at' => '2027-03-01 12:00:00'], $member);
        $this->overview($member)->assertSee('For you')->assertSee('Your EXNEXT draft')->assertSee('My invented draft title')
            ->assertSee('Last saved at 07:00 on 1 March 2027 (Raleigh time). '.$deadline)->assertSee('href="'.route('submissions.mine', $draft->id).'"', false);

        $untitled = $this->member();
        $this->makeDraft(['title' => null], $untitled);
        $this->overview($untitled)->assertSee('Untitled draft');

        $late = $this->member();
        $this->makeDraft(['title' => 'A late invented draft'], $late);
        $this->travelTo('2027-03-11 12:00:00');
        $this->overview($late)->assertSee('The deadline has passed. This draft was not submitted.')->assertDontSee('Abstracts are due on');
        $this->travelTo('2027-03-01 12:00:00');

        $review = $this->member();
        [$row] = $this->makeRevising(['title' => 'An invented review title'], $review, decisionDue: null, status: Submission::SUBMITTED);
        $this->overview($review)->assertSee('Your EXNEXT submission · '.$row->reference)->assertSee('An invented review title')
            ->assertSee('In review. Decisions go out on 15 March 2027.');

        Conference::query()->update(['decisions_on' => null]);
        $this->overview($review)->assertSee('In review.')->assertDontSee('Decisions go out on');

        $revised = $this->member();
        $this->makeRevising(user: $revised, decisionDue: null, status: Submission::REVISED);
        $this->overview($revised)->assertSee('Revision received. The editor checks the revised abstract.');

        foreach ([Submission::REVISING => 'Revisions requested', Submission::ACCEPTED => 'Accepted', Submission::REJECTED => 'Not accepted'] as $status => $label) {
            $decided = $this->member();
            $this->makeRevising(user: $decided, decisionDue: null, status: $status);
            $this->overview($decided)->assertSee('<strong>Decision: '.$label.'.</strong>', false)->assertSee('Open your submission page for the feedback.');
        }
    }

    public function test_only_rows_with_the_members_user_id_are_listed_never_by_address(): void
    {
        $member = $this->member(['email' => 'mira.rows@example.test']);
        $other = $this->member();
        $this->makeDraft(['title' => 'A guest typed this address', 'email' => 'mira.rows@example.test']);
        $this->makeDraft(['title' => 'Another members draft'], $other);
        $this->makeDraft(['title' => 'My own listed draft'], $member);

        $this->overview($member)->assertSee('My own listed draft')->assertDontSee('A guest typed this address')->assertDontSee('Another members draft');
    }

    public function test_the_tile_counts_submitted_rows_of_the_newest_conference_and_links_to_its_submit_tab(): void
    {
        $member = $this->member();
        $this->makeRevising(user: $member, decisionDue: null, status: Submission::SUBMITTED);
        $this->makeRevising(user: $member, decisionDue: null, status: Submission::ACCEPTED);
        $this->makeDraft([], $member);
        $this->makeRevising(user: $this->member(), decisionDue: null, status: Submission::SUBMITTED);

        $page = $this->overview($member)->assertSee('EXNEXT submissions')
            ->assertSee('href="'.route('conferences.show', [$this->conference, 'submit']).'"', false);
        $this->assertMatchesRegularExpression('#<b>2</b><span>EXNEXT submissions</span>#', $page->getContent());

        $this->conference->forceFill(['submissions_on_platform' => false])->save();
        $this->overview($member)->assertDontSee('EXNEXT submissions')->assertSee('Your EXNEXT submission');
    }

    public function test_no_tile_and_no_rows_without_submissions(): void
    {
        $this->overview($this->member())->assertDontSee('EXNEXT submissions')->assertDontSee('Your EXNEXT')->assertDontSee('/submissions/mine/', false);
    }

    public function test_the_number_of_queries_is_the_same_for_one_and_four_rows(): void
    {
        $count = function (User $member): int {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->overview($member);

            return $queries;
        };
        $one = $this->member();
        $this->makeDraft([], $one);
        $few = $this->member();
        foreach (['EXA', 'EXB', 'EXC', 'EXD'] as $name) {
            $conference = Conference::factory()->upcoming()->create(['name' => $name, 'slug' => strtolower($name), 'submissions_on_platform' => true, 'submission_deadline_at' => '2027-03-10 04:59:00']);
            $this->makeDraft(['conference_id' => $conference->id], $few);
        }

        $this->assertSame($count($one), $count($few));
    }

    public function test_titles_are_escaped(): void
    {
        $member = $this->member();
        $this->makeDraft(['title' => '<script>alert(1)</script> Invented'], $member);

        $html = $this->overview($member)->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Invented', $html);
    }
}
