<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-07: the table of the submissions of a conference, the filters, the own row and the links on the Conference tab. */
class ConferenceSubmissionListTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc28', 'name' => 'ERNC28', 'theme' => 'An invented theme', 'submissions_on_platform' => true,
            'timezone' => 'America/New_York', 'time_label' => 'Raleigh time', 'submission_deadline_at' => '2029-01-09 04:59:00',
        ]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @param array<string, mixed> $attributes */
    private function make(array $attributes = []): Submission
    {
        return Submission::factory()->create($attributes + ['conference_id' => $this->conference->id]);
    }

    private function list(?User $user = null, string $query = ''): TestResponse
    {
        return $this->actingAs($user ?? $this->team)->get('/admin/conference/ernc28/submissions'.$query);
    }

    /** @return array<string, array{Role}> */
    public static function roles(): array
    {
        return ['conference team' => [Role::ConferenceTeam], 'final editor' => [Role::FinalEditor], 'admin' => [Role::Admin]];
    }

    public function test_lists_submitted_and_not_drafts_and_counts_drafts(): void
    {
        $this->make(['title' => 'Submitted one', 'reference' => 'ERNC28-001']);
        $this->make(['title' => 'Revising one', 'reference' => 'ERNC28-002', 'status' => Submission::REVISING]);
        Submission::factory()->draft()->create(['conference_id' => $this->conference->id, 'title' => 'A secret draft title']);
        Submission::factory()->create(['title' => 'Other conference title']);

        $this->list()->assertOk()->assertSee('ERNC28 submissions')->assertSee('2 submissions')
            ->assertSee('1 draft not submitted')->assertSee('Submitted one')->assertSee('Revising one')
            ->assertDontSee('A secret draft title')->assertDontSee('Other conference title');

        Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $this->list()->assertSee('2 drafts not submitted');
    }

    public function test_the_singular_for_one_submission(): void
    {
        $this->make();
        $this->list()->assertSee('1 submission')->assertDontSee('1 submissions')->assertDontSee('not submitted');
    }

    #[DataProvider('roles')]
    public function test_own_row_shows_only_number_and_your_own_submission(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create();
        $this->make(['reference' => 'ERNC28-001', 'title' => 'Someone elses invented title']);
        $this->make(['reference' => 'ERNC28-002', 'title' => 'My invented own title', 'strand' => 'My own strand', 'user_id' => $user->id, 'author_name' => 'Own Invented Name']);

        $response = $this->list($user)->assertOk()->assertSee('Your own submission')->assertSee('Someone elses invented title');
        $response->assertSee('ERNC28-002')->assertDontSee('My invented own title')->assertDontSee('Own Invented Name')->assertDontSee('My own strand');
        $own = Submission::where('reference', 'ERNC28-002')->first();
        $response->assertDontSee('/submissions/'.$own->id);
        $this->assertSame(1, substr_count($response->getContent(), '>Open<'));
    }

    public function test_own_row_is_recognised_by_address_without_an_account_link_even_in_another_case(): void
    {
        $this->make(['reference' => 'ERNC28-001', 'title' => 'Someone elses invented title']);
        $own = $this->make(['reference' => 'ERNC28-002', 'title' => 'Own by address title', 'user_id' => null]);
        DB::table('submissions')->where('id', $own->id)->update(['email' => strtoupper($this->team->email)]);

        $this->list()->assertSee('Your own submission')->assertSee('Someone elses invented title')->assertDontSee('Own by address title');
        $this->list($this->team, '?q=Own by address')->assertSee('No submission matches.');
    }

    public function test_own_row_is_never_matched_by_search_or_status_filter(): void
    {
        $this->make(['reference' => 'ERNC28-001', 'title' => 'Matching title one']);
        $this->make(['reference' => 'ERNC28-002', 'title' => 'Matching title two', 'user_id' => $this->team->id]);

        $this->list($this->team, '?q=Matching')->assertSee('Matching title one')->assertDontSee('Your own submission')->assertDontSee('ERNC28-002')
            ->assertSee('1 of 2 submissions');
        $this->list($this->team, '?q=ERNC28-002')->assertSee('No submission matches.')->assertDontSee('Your own submission');
        $this->list($this->team, '?status=received')->assertSee('Matching title one')->assertDontSee('Your own submission');
        $this->list($this->team)->assertSee('Your own submission');
    }

    public function test_search_by_title_reference_and_author_and_not_by_email(): void
    {
        $this->make(['reference' => 'ERNC28-001', 'title' => 'Alpha invented title', 'author_name' => 'Zed Invented', 'email' => 'zed.hidden@example.org']);
        $this->make(['reference' => 'ERNC28-002', 'title' => 'Beta invented title', 'author_name' => 'Yan Invented']);

        $this->list($this->team, '?q=alpha')->assertSee('Alpha invented title')->assertDontSee('Beta invented title');
        $this->list($this->team, '?q=28-002')->assertSee('Beta invented title')->assertDontSee('Alpha invented title');
        $this->list($this->team, '?q=yan')->assertSee('Beta invented title')->assertDontSee('Alpha invented title');
        // Without the accents, as in the public search.
        $this->make(['reference' => 'ERNC28-003', 'title' => 'Gamma invented title', 'author_name' => 'Zoë Müller']);
        $this->list($this->team, '?q=Zoe+Muller')->assertSee('Gamma invented title')->assertDontSee('Beta invented title')->assertSee('value="Zoe Muller"', false);
        $this->list($this->team, '?q=m%C3%BCller')->assertSee('Gamma invented title');
        $this->list($this->team, '?q=zed.hidden')->assertSee('No submission matches.');
        $this->list($this->team, '?q=example.org')->assertSee('No submission matches.');
    }

    public function test_a_search_over_200_characters_is_ignored(): void
    {
        $this->make(['title' => 'Alpha invented title']);
        $this->make(['title' => 'Beta invented title']);

        $this->list($this->team, '?q='.str_repeat('a', 201))->assertSee('Alpha invented title')->assertSee('Beta invented title')->assertDontSee('Clear the filters');
    }

    public function test_an_unknown_status_is_ignored(): void
    {
        $this->make(['title' => 'Alpha invented title']);

        $this->list($this->team, '?status=accepted')->assertSee('Alpha invented title')->assertDontSee('Clear the filters');
        $this->list($this->team, '?status[]=received')->assertSee('Alpha invented title')->assertDontSee('Clear the filters');
        $this->list($this->team, '?q[]=x')->assertSee('Alpha invented title');
    }

    public function test_review_status_filter(): void
    {
        $this->make(['title' => 'Alpha invented title']);

        $this->list($this->team, '?status=received')->assertSee('Alpha invented title')->assertSee('1 of 1 submission.');
        $this->list($this->team, '?status=in-review')->assertSee('No submission matches.')->assertDontSee('Alpha invented title');
        $this->list($this->team, '?status=complete')->assertSee('No submission matches.');
    }

    public function test_every_row_says_received_not_decided_not_sent_today(): void
    {
        $this->make(['status' => Submission::ACCEPTED]);

        $this->list()->assertSeeInOrder(['None yet', 'Received', 'Not decided', 'Not sent'])
            ->assertSee('Number')->assertSee('Title and corresponding author')->assertSee('Strand and format')
            ->assertSee('Reviewers')->assertSee('Review status')->assertSee('Final decision')->assertSee('Sent to author')
            ->assertSee('Three separate things: the review status is internal', false)
            ->assertSee('Presentation, in person');
    }

    public function test_sorted_by_number_naturally(): void
    {
        $this->make(['reference' => 'ERNC28-1000', 'title' => 'Thousandth title']);
        $this->make(['reference' => 'ERNC28-999', 'title' => 'Nine ninety nine title']);
        $this->make(['reference' => 'ERNC28-002', 'title' => 'Second title']);

        $this->list()->assertSeeInOrder(['Second title', 'Nine ninety nine title', 'Thousandth title']);
    }

    public function test_deadline_line_in_the_conference_zone_and_left_out_without_deadline(): void
    {
        $this->list()->assertSee('Abstracts are due on Monday 8 January 2029, 23:59 (Raleigh time)');

        $this->conference->forceFill(['submission_deadline_at' => null])->save();
        $this->list()->assertDontSee('Abstracts are due on');
    }

    public function test_no_email_address_on_the_list(): void
    {
        $this->make(['email' => 'private.person@example.org']);

        $this->list()->assertOk()->assertDontSee('private.person@example.org')->assertDontSee('@example.org');
    }

    public function test_script_in_title_and_name_shows_as_text(): void
    {
        $this->make(['title' => '<script>alert(1)</script>', 'author_name' => '<script>alert(2)</script>']);

        $this->list()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertSee('&lt;script&gt;alert(2)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert', false);
    }

    public function test_exactly_one_h1(): void
    {
        $this->make();

        $this->assertSame(1, substr_count($this->list()->getContent(), '<h1'));
    }

    public function test_the_page_title_holds_the_conference(): void
    {
        $this->list()->assertSee('<title>Submissions | ERNC28 | Admin area', false);
    }

    public function test_an_empty_conference(): void
    {
        $this->list()->assertSee('No submissions yet.')->assertSee('0 submissions');
    }

    public function test_index_link_for_switch_on_and_for_switch_off_with_submissions_only(): void
    {
        $this->make();
        $this->make();
        $off = Conference::factory()->create(['slug' => 'ernc20', 'name' => 'ERNC20', 'submissions_on_platform' => false]);
        $offWith = Conference::factory()->create(['slug' => 'ernc21', 'name' => 'ERNC21', 'submissions_on_platform' => false]);
        Submission::factory()->create(['conference_id' => $offWith->id]);
        Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);

        $response = $this->actingAs($this->team)->get('/admin/conference')->assertOk();
        $response->assertSee('/admin/conference/ernc28/submissions', false)->assertSee('Submissions (2)')
            ->assertSee('/admin/conference/ernc21/submissions', false)->assertSee('Submissions (1)')
            ->assertDontSee('/admin/conference/ernc20/submissions', false);
        $this->assertNotNull($off);
    }

    public function test_the_nav_chip_counts_and_a_chip_is_only_for_the_gate(): void
    {
        $this->make();
        $this->list()->assertSee('Submissions (1)')->assertSee('Author claims (0)');
        // A reviewer alone is refused the page, so no chip is ever shown to one.
        $this->actingAs(User::factory()->withRoles(Role::Reviewer)->create())->get('/admin/conference')->assertDontSee('Submissions (');
    }

    public function test_final_editor_sees_the_submissions_card_and_no_manage_links_or_chips(): void
    {
        $this->make();
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();

        $this->actingAs($editor)->get('/admin/conference')->assertOk()
            ->assertSee('Submissions (1)')->assertSee('ERNC28: An invented theme')->assertSee('/admin/conference/ernc28/submissions', false)
            ->assertDontSee('Add a conference')->assertDontSee('/abstracts')->assertDontSee('/claims')->assertDontSee('/sponsors')
            ->assertDontSee('The submissions for review will appear here.');

        $page = $this->list($editor)->assertOk();
        $page->assertSee('Submissions (1)')->assertDontSee('>Details<', false)->assertDontSee('Abstracts (')->assertDontSee('Author claims')->assertDontSee('/admin/conference/ernc28/book', false)
            ->assertDontSee('/admin/conference/ernc28/program', false);
    }

    public function test_final_editor_without_a_conference_taking_submissions(): void
    {
        $this->conference->forceFill(['submissions_on_platform' => false])->save();
        $editor = User::factory()->withRoles(Role::FinalEditor)->create();

        $this->actingAs($editor)->get('/admin/conference')->assertOk()->assertSee('No conference takes submissions on this site yet.');
    }

    public function test_reviewer_only_sees_the_link_my_reviews(): void
    {
        $this->make();
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create();

        $this->actingAs($reviewer)->get('/admin/conference')->assertOk()->assertSee('My reviews')->assertSee('href="'.route('admin.conference.reviews.index').'"', false)
            ->assertDontSee('The submissions for review will appear here.')->assertDontSee('/submissions', false);
    }
}
