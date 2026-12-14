<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-08: the choice of one or two reviewers, who may be offered, and the removal of an open assignment. Time is pinned. */
class SubmissionReviewerAssignTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private Submission $submission;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        Mail::fake();
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->submission = Submission::factory()->create(['conference_id' => $this->conference->id]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    private function reviewer(string $first = 'Rita', string $last = 'Reviewer'): User
    {
        return User::factory()->withRoles(Role::Reviewer)->create(['first_name' => $first, 'last_name' => $last]);
    }

    private function url(?Submission $submission = null): string
    {
        return '/admin/conference/ernc28/submissions/'.($submission ?? $this->submission)->id;
    }

    /** @param  list<User>  $people */
    private function assign(array $people, ?Submission $submission = null): TestResponse
    {
        return $this->actingAs($this->team)->post($this->url($submission).'/reviewers', ['reviewers' => array_map(fn (User $p) => (string) $p->id, $people)]);
    }

    private function refusal(string $message): void
    {
        $this->actingAs($this->team)->get($this->url())->assertSee($message);
    }

    public function test_one_reviewer_can_be_assigned(): void
    {
        $rita = $this->reviewer();

        $this->assign([$rita])->assertRedirect($this->url().'#reviews')->assertSessionHas('status', 'Assigned: '.$rita->full_name.'.');

        $row = SubmissionReview::sole();
        $this->assertSame($this->submission->id, $row->submission_id);
        $this->assertSame($rita->id, $row->reviewer_id);
        $this->assertSame($this->team->id, $row->assigned_by);
        $this->assertSame('open', $row->status);
        $this->assertSame('2028-12-01 12:00:00', $row->assigned_at->format('Y-m-d H:i:s'));
        $this->assertNull($row->recommendation);
        $this->assertNull($row->comments);
        $this->assertNull($row->completed_at);
        $log = ContentLog::sole();
        $this->assertSame(['submission', 'assigned', $this->team->id, $this->submission->id], [$log->kind, $log->action, $log->actor_id, $log->item_id]);
    }

    public function test_two_reviewers_can_be_assigned(): void
    {
        $one = $this->reviewer('Anna', 'Alder');
        $two = $this->reviewer('Bo', 'Birch');

        $this->assign([$two, $one])->assertSessionHas('status', 'Assigned: '.$two->full_name.' and '.$one->full_name.'.');

        $this->assertEqualsCanonicalizing([$one->id, $two->id], SubmissionReview::pluck('reviewer_id')->all());
        $this->assertSame(2, ContentLog::where('kind', 'submission')->where('action', 'assigned')->count());
        $this->actingAs($this->team)->get($this->url())->assertOk()->assertSee($one->full_name.' has been asked. The review is open.')
            ->assertSee($two->full_name.' has been asked. The review is open.')->assertDontSee('Assign the reviewers');
    }

    public function test_none_is_refused_with_the_message(): void
    {
        $this->reviewer();

        $this->actingAs($this->team)->post($this->url().'/reviewers', [])->assertRedirect($this->url().'#reviews')
            ->assertSessionHasErrors(['reviewers' => 'Please choose one or two reviewers.']);
        $this->actingAs($this->team)->post($this->url().'/reviewers', ['reviewers' => []])->assertSessionHasErrors(['reviewers' => 'Please choose one or two reviewers.']);
        $this->assertSame(0, SubmissionReview::count());
        $this->assertSame(0, ContentLog::count());
        $this->actingAs($this->team)->followingRedirects()->post($this->url().'/reviewers', [])->assertSee('Not saved.')->assertSee('Please choose one or two reviewers.');
    }

    public function test_three_are_refused(): void
    {
        $people = [$this->reviewer('A', 'One'), $this->reviewer('B', 'Two'), $this->reviewer('C', 'Three')];

        $this->assign($people)->assertSessionHasErrors(['reviewers' => 'Please choose one or two reviewers.']);

        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_a_third_assignment_is_refused_when_two_places_are_taken(): void
    {
        $first = $this->reviewer('A', 'One');
        $second = $this->reviewer('B', 'Two');
        $third = $this->reviewer('C', 'Three');
        $this->assign([$first, $second]);

        $this->assign([$third])->assertSessionHasErrors(['reviewers' => 'This submission has its reviewers.']);

        $this->assertSame(2, SubmissionReview::count());
    }

    public function test_two_are_refused_when_one_place_is_free(): void
    {
        $first = $this->reviewer('A', 'One');
        $second = $this->reviewer('B', 'Two');
        $third = $this->reviewer('C', 'Three');
        $this->assign([$first]);

        $this->assign([$second, $third])->assertSessionHasErrors(['reviewers' => 'Please choose one reviewer.']);
        $this->assertSame(1, SubmissionReview::count());

        $this->actingAs($this->team)->get($this->url())->assertSee('Choose one more member who holds the role "Reviewer".');
        $this->assign([$second])->assertSessionHasNoErrors();
        $this->assertSame(2, SubmissionReview::count());
    }

    public function test_a_member_without_the_role_is_refused(): void
    {
        $plain = User::factory()->create();
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $admin = User::factory()->withRoles(Role::Admin)->create();

        foreach ([$plain, $editor, $admin] as $person) {
            $this->assign([$person])->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        }
        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_an_ended_account_is_refused(): void
    {
        $gone = $this->reviewer();
        $gone->forceFill(['membership_ended_at' => now()])->save();
        $unapproved = User::factory()->unapproved()->withRoles(Role::Reviewer)->create();

        $this->assign([$gone])->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assign([$unapproved])->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_a_member_who_asked_to_end_the_membership_is_refused(): void
    {
        $leaving = $this->reviewer();
        $leaving->forceFill(['membership_end_requested_at' => now()])->save();

        $this->assign([$leaving])->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->actingAs($this->team)->get($this->url())->assertDontSee($leaving->full_name);
    }

    public function test_the_author_by_account_is_refused_and_not_offered(): void
    {
        $author = $this->reviewer('Ada', 'Author');
        $own = Submission::factory()->forUser($author)->create(['conference_id' => $this->conference->id, 'email' => 'someone.else@example.org']);
        $other = $this->reviewer('Ora', 'Other');

        $this->actingAs($this->team)->get($this->url($own))->assertDontSee('id="r-reviewer-'.$author->id.'"', false)->assertSee('Ora Other');
        $this->assign([$author], $own)->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_the_author_by_address_any_case_is_refused_and_not_offered(): void
    {
        $author = $this->reviewer('Ada', 'Author');
        $author->forceFill(['email' => 'Ada.Author@Example.org'])->save();
        $own = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => ' ADA.author@example.ORG ']);
        $this->reviewer('Ora', 'Other');

        $this->actingAs($this->team)->get($this->url($own))->assertDontSee('id="r-reviewer-'.$author->id.'"', false)->assertSee('Ora Other');
        $this->assign([$author], $own)->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_a_reviewer_who_declared_a_conflict_is_refused_and_not_offered(): void
    {
        $declared = $this->reviewer('Cora', 'Conflict');
        $this->reviewer('Ora', 'Other');
        SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $declared->id]);

        $this->actingAs($this->team)->get($this->url())->assertDontSee('id="r-reviewer-'.$declared->id.'"', false)->assertSee('Ora Other')
            ->assertSee('Cora Conflict handed this review back: conflict of interest.');
        $this->assign([$declared])->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_someone_already_assigned_is_not_offered_and_is_refused(): void
    {
        $asked = $this->reviewer('Anna', 'Asked');
        $this->reviewer('Ora', 'Other');
        $this->assign([$asked]);

        $page = $this->actingAs($this->team)->get($this->url());
        $page->assertSee('id="r-reviewer-', false)->assertDontSee('id="r-reviewer-'.$asked->id.'"', false);
        $this->assign([$asked])->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(1, SubmissionReview::count());
    }

    /** @return array<string, array{mixed}> */
    public static function wrongInput(): array
    {
        return [
            'a string' => ['7'],
            'text in a list' => [['abc']],
            'a nested list' => [[['1']]],
            'a decimal' => [['1.5']],
            'zero' => [['0']],
            'a negative number' => [['-3']],
            'a repeated id' => [['{id}', '{id}']],
            'an unknown id' => [['99999']],
        ];
    }

    #[DataProvider('wrongInput')]
    public function test_every_refusal_has_the_same_message(mixed $input): void
    {
        $person = $this->reviewer();
        $input = is_array($input) ? array_map(fn ($v) => $v === '{id}' ? (string) $person->id : $v, $input) : $input;

        $this->actingAs($this->team)->post($this->url().'/reviewers', ['reviewers' => $input])
            ->assertSessionHasErrors(['reviewers' => 'Please choose from the list.']);
        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_an_admin_without_the_reviewer_role_is_not_offered(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Adam', 'last_name' => 'Admin']);
        $this->reviewer('Ora', 'Other');

        $this->actingAs($admin)->get($this->url())->assertSee('Ora Other')->assertDontSee('id="r-reviewer-'.$admin->id.'"', false);
    }

    public function test_a_team_member_with_the_reviewer_role_may_be_assigned(): void
    {
        $both = User::factory()->withRoles(Role::ConferenceTeam, Role::Reviewer)->create(['first_name' => 'Tamsin', 'last_name' => 'Both']);

        $this->assign([$both])->assertSessionHasNoErrors();

        $this->assertSame($both->id, SubmissionReview::sole()->reviewer_id);
    }

    #[DataProvider('decided')]
    public function test_assigning_is_refused_once_a_decision_was_sent(string $status): void
    {
        $person = $this->reviewer();
        $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer('Old', 'Reviewer')->id]);
        $this->submission->forceFill(['status' => $status])->save();

        $this->assign([$person])->assertSessionHasErrors(['reviewers' => 'The reviewers can no longer be changed for this submission.']);
        $this->actingAs($this->team)->delete($this->url().'/reviewers/'.$row->id)
            ->assertSessionHasErrors(['reviewers' => 'The reviewers can no longer be changed for this submission.']);
        $this->assertSame(1, SubmissionReview::count());
        $this->actingAs($this->team)->get($this->url())->assertDontSee('Assign the reviewers')->assertDontSee('Change the reviewers');
    }

    /** @return array<string, array{string}> */
    public static function decided(): array
    {
        return ['accepted' => [Submission::ACCEPTED], 'revising' => [Submission::REVISING], 'revised' => [Submission::REVISED], 'rejected' => [Submission::REJECTED]];
    }

    public function test_an_open_assignment_can_be_removed_and_the_place_is_offered_again(): void
    {
        $asked = $this->reviewer('Anna', 'Asked');
        $other = $this->reviewer('Bo', 'Birch');
        $this->assign([$asked, $other]);
        $row = SubmissionReview::where('reviewer_id', $asked->id)->sole();

        $page = $this->actingAs($this->team)->get($this->url());
        $page->assertSee('Change the reviewers')->assertSee('Remove Anna Asked')->assertSee('Remove Bo Birch');

        $this->actingAs($this->team)->delete($this->url().'/reviewers/'.$row->id)->assertRedirect($this->url().'#reviews')
            ->assertSessionHas('status', 'Removed. The place is free again.');

        $this->assertSame(1, SubmissionReview::count());
        $log = ContentLog::where('action', 'unassigned')->sole();
        $this->assertSame(['submission', $this->team->id, $this->submission->id], [$log->kind, $log->actor_id, $log->item_id]);
        $this->actingAs($this->team)->get($this->url())->assertSee('Choose one more member who holds the role "Reviewer".')
            ->assertSee('id="r-reviewer-'.$asked->id.'"', false);
    }

    public function test_a_done_review_cannot_be_removed(): void
    {
        $row = SubmissionReview::factory()->done()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer()->id]);

        $this->actingAs($this->team)->delete($this->url().'/reviewers/'.$row->id)->assertSessionHasErrors(['reviewers' => 'A finished review stays.']);

        $this->assertSame(1, SubmissionReview::where('status', 'done')->count());
        $this->actingAs($this->team)->get($this->url())->assertDontSee('Change the reviewers');
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_conflict_row_cannot_be_removed(): void
    {
        $row = SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer()->id]);

        $this->actingAs($this->team)->delete($this->url().'/reviewers/'.$row->id)->assertNotFound();

        $this->assertSame(1, SubmissionReview::count());
    }

    public function test_a_reviewer_who_left_shows_the_free_place_and_the_place_can_be_filled(): void
    {
        $left = $this->reviewer('Lena', 'Left');
        $stays = $this->reviewer('Sam', 'Stays');
        $new = $this->reviewer('Nina', 'New');
        $this->assign([$left, $stays]);
        $leftRow = SubmissionReview::where('reviewer_id', $left->id)->sole();
        // As AnonymizeMember does it.
        $leftRow->forceFill(['reviewer_id' => null])->save();

        $page = $this->actingAs($this->team)->get($this->url());
        $page->assertSee('The reviewer left: choose another.')->assertSee('Remove this place')->assertSee('Sam Stays has been asked.')
            ->assertSee('Choose one more member who holds the role "Reviewer".')->assertSee('id="r-reviewer-'.$new->id.'"', false);

        $this->assign([$new])->assertSessionHasNoErrors();

        $this->assertNull(SubmissionReview::find($leftRow->id));
        $this->assertEqualsCanonicalizing([$stays->id, $new->id], SubmissionReview::pluck('reviewer_id')->all());
        $this->assertSame(1, ContentLog::where('action', 'unassigned')->count());
    }

    public function test_a_reviewer_who_lost_the_role_counts_as_a_free_place(): void
    {
        $lost = $this->reviewer('Lia', 'Lost');
        $new = $this->reviewer('Nina', 'New');
        $other = $this->reviewer('Otto', 'Other');
        $this->assign([$lost, $other]);
        $lost->roles()->delete();

        $this->actingAs($this->team)->get($this->url())->assertSee('The reviewer left: choose another.');
        $this->assign([$new])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$other->id, $new->id], SubmissionReview::pluck('reviewer_id')->all());
    }

    public function test_the_log_lines_hold_ids_only(): void
    {
        $person = $this->reviewer('Quirin', 'Quartz');
        $this->assign([$person]);
        $this->actingAs($this->team)->delete($this->url().'/reviewers/'.SubmissionReview::sole()->id);

        foreach (ContentLog::all() as $line) {
            $text = json_encode($line->getAttributes());
            $this->assertStringNotContainsString('Quartz', $text);
            $this->assertStringNotContainsString($this->submission->title, $text);
            $this->assertStringNotContainsString('@', $text);
        }
        $this->assertSame(2, ContentLog::count());
    }

    public function test_a_get_on_the_reviewers_address_answers_405(): void
    {
        $this->actingAs($this->team)->get($this->url().'/reviewers')->assertStatus(405);
    }

    public function test_the_pool_message_shows_when_nobody_can_be_asked(): void
    {
        $this->actingAs($this->team)->get($this->url())->assertSee('No reviewer yet.')->assertSee('No member who holds the role "Reviewer" can be asked for this submission.', false)
            ->assertDontSee('Assign the reviewers');
    }

    public function test_the_form_says_one_or_two_and_has_a_hidden_legend(): void
    {
        $this->reviewer();

        $this->actingAs($this->team)->get($this->url())->assertSee('No review yet. Choose one or two members who hold the role "Reviewer".')
            ->assertSee('<legend class="x-vh">Reviewers</legend>', false)->assertSee('Assign the reviewers')->assertSee('name="reviewers[]"', false);
    }

    public function test_the_log_lines_read_in_plain_words(): void
    {
        $this->assign([$this->reviewer()]);
        $this->actingAs($this->team)->delete($this->url().'/reviewers/'.SubmissionReview::sole()->id);

        $lines = ContentLog::orderBy('id')->get()->map(fn (ContentLog $row) => LogLines::describe('content', $row))->all();

        $this->assertSame(['Asked a reviewer for submission '.$this->submission->id, 'Removed a reviewer from submission '.$this->submission->id], $lines);
    }

    public function test_the_table_has_the_agreed_columns_and_short_index_names(): void
    {
        $this->assertSame(
            ['id', 'submission_id', 'reviewer_id', 'assigned_by', 'status', 'recommendation', 'comments', 'assigned_at', 'completed_at', 'created_at', 'updated_at'],
            Schema::getColumnListing('submission_reviews'),
        );
        $names = array_column(Schema::getIndexes('submission_reviews'), 'name');
        $this->assertContains('sub_reviews_submission_reviewer_unique', $names);
        $this->assertContains('sub_reviews_reviewer_status_index', $names);
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(64, strlen($name));
        }
    }

    public function test_a_review_refuses_an_unknown_state_or_recommendation(): void
    {
        $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id]);

        $this->expectException(\LogicException::class);
        $row->forceFill(['status' => 'finished'])->save();
    }

    public function test_the_same_person_cannot_be_on_a_submission_twice_in_the_table(): void
    {
        $person = $this->reviewer();
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $person->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $person->id]);
    }

    public function test_deleting_a_submission_deletes_its_reviews(): void
    {
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer()->id]);

        $this->submission->delete();

        $this->assertSame(0, SubmissionReview::count());
    }
}
