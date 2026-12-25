<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/**
 * R5-17: the submission lines of "Needs attention". Time is pinned to 1 December 2028. Every person, title and address is
 * invented, and every line is checked for the roles that may act on it and for those that may not.
 */
class SubmissionAttentionTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    private User $team;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->reviewer = User::factory()->withRoles(Role::Reviewer)->create();
    }

    private function overview(User $user): string
    {
        return $this->actingAs($user)->get('/admin')->assertOk()->getContent();
    }

    /** The roles that must not see a line, one account each. @return list<User> */
    private function others(Role ...$except): array
    {
        $roles = array_filter([Role::Editor, Role::LectureTeam, Role::DatabaseLead, Role::Reviewer, Role::ConferenceTeam, Role::FinalEditor], fn (Role $role) => ! in_array($role, $except, true));

        return array_map(fn (Role $role) => User::factory()->withRoles($role)->create(), array_values($roles));
    }

    private function submitted(array $attributes = []): Submission
    {
        return Submission::factory()->create($attributes + ['conference_id' => $this->conference->id]);
    }

    private function assertLine(User $user, string $text): void
    {
        $this->assertStringContainsString($text, $this->overview($user));
    }

    private function assertNoLine(User $user, string $text): void
    {
        $this->assertStringNotContainsString($text, $this->overview($user));
    }

    // No reviewers yet

    public function test_no_reviewers_yet_for_the_team_and_admin_with_singular_and_plural(): void
    {
        // The setup submission has no reviewer row.
        $this->assertLine($this->team, '1 submission has no reviewers yet');
        $this->assertLine($this->admin, '1 submission has no reviewers yet');
        $this->submitted();
        $this->assertLine($this->team, '2 submissions have no reviewers yet');
        $this->assertLine($this->team, 'Owner: Conference team');
        $this->assertLine($this->team, 'Assign reviewers');
    }

    public function test_no_reviewers_yet_is_not_shown_to_the_other_roles(): void
    {
        $this->submitted();
        foreach ($this->others(Role::ConferenceTeam) as $person) {
            $this->assertNoLine($person, 'no reviewers yet');
        }
    }

    public function test_a_submission_with_a_reviewer_a_decision_a_draft_or_another_state_is_not_counted_as_without_reviewers(): void
    {
        $this->openReview();
        $this->submitted(['status' => Submission::DRAFT]);
        $decided = $this->submitted();
        SubmissionDecision::factory()->create(['submission_id' => $decided->id]);
        $this->submitted(['status' => Submission::ACCEPTED]);
        $this->assertNoLine($this->team, 'no reviewers yet');
    }

    // Places that need a new reviewer

    public function test_places_that_need_a_new_reviewer_count_a_handback_and_a_reviewer_who_left(): void
    {
        $handBack = $this->submitted();
        SubmissionReview::factory()->conflict()->create(['submission_id' => $handBack->id, 'reviewer_id' => $this->reviewer->id]);
        $left = $this->submitted();
        SubmissionReview::factory()->create(['submission_id' => $left->id, 'reviewer_id' => User::factory()->create()->id]);
        $this->assertLine($this->team, '2 places need a new reviewer');
        $this->assertLine($this->team, '1 submission has no reviewers yet');

        $this->submission->delete();
        $this->assertNoLine($this->team, 'no reviewers yet');
        $this->assertLine($this->team, '2 places need a new reviewer');
    }

    public function test_one_place_reads_in_the_singular_and_a_replaced_reviewer_takes_the_line_away(): void
    {
        $handBack = $this->submitted();
        SubmissionReview::factory()->conflict()->create(['submission_id' => $handBack->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertLine($this->team, '1 place needs a new reviewer');
        SubmissionReview::factory()->create(['submission_id' => $handBack->id, 'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id]);
        $this->assertNoLine($this->team, 'a new reviewer');
    }

    public function test_places_line_is_for_the_team_only(): void
    {
        SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertLine($this->admin, '1 place needs a new reviewer');
        foreach ($this->others(Role::ConferenceTeam) as $person) {
            $this->assertNoLine($person, 'a new reviewer');
        }
    }

    // The final editor

    public function test_saved_decisions_that_are_not_sent_show_for_the_final_editor_and_admin_only(): void
    {
        $this->saved();
        $second = $this->submitted();
        $this->saved('reject', $second);
        $this->assertLine($this->editor, '2 decisions are saved but not sent to the author');
        $this->assertLine($this->admin, '2 decisions are saved but not sent to the author');
        $this->assertLine($this->editor, 'Owner: Final editor');
        foreach ($this->others(Role::FinalEditor) as $person) {
            $this->assertNoLine($person, 'saved but not sent');
        }
        $this->assertNoLine($this->team, 'saved but not sent');
    }

    public function test_one_saved_decision_reads_in_the_singular_and_a_sent_or_waiting_one_is_not_counted(): void
    {
        $this->saved();
        $this->assertLine($this->editor, '1 decision is saved but not sent to the author');
        $waiting = $this->submitted();
        $this->saved('accept', $waiting, ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);
        $sent = $this->submitted(['status' => Submission::ACCEPTED]);
        $this->saved('accept', $sent, ['sent_at' => now()]);
        $this->assertLine($this->editor, '1 decision is saved but not sent to the author');
    }

    public function test_submissions_with_all_their_reviews_wait_for_a_decision(): void
    {
        $this->finished();
        $this->assertLine($this->editor, '1 submission has all its reviews and waits for a decision');
        $this->assertLine($this->admin, '1 submission has all its reviews and waits for a decision');
        $inReview = $this->submitted();
        $this->finished($inReview);
        $this->openReview($inReview);
        $second = $this->submitted();
        $this->finished($second);
        $this->finished($second);
        $this->assertLine($this->editor, '2 submissions have all their reviews and wait for a decision');
        $this->assertLine($this->editor, 'Decide');
        foreach ($this->others(Role::FinalEditor) as $person) {
            $this->assertNoLine($person, 'wait for a decision');
        }
        $this->assertNoLine($this->team, 'wait for a decision');
    }

    public function test_a_decided_submission_no_longer_waits_for_a_decision(): void
    {
        $this->finished();
        $this->saved();
        $this->assertNoLine($this->editor, 'waits for a decision');
    }

    public function test_revisions_wait_for_the_final_editor(): void
    {
        $this->submitted(['status' => Submission::REVISED]);
        $this->assertLine($this->editor, '1 revision waits for the final editor');
        $this->submitted(['status' => Submission::REVISED]);
        $decided = $this->submitted(['status' => Submission::REVISED]);
        SubmissionDecision::factory()->result('accept', 2)->create(['submission_id' => $decided->id]);
        $this->assertLine($this->editor, '2 revisions wait for the final editor');
        $this->assertLine($this->admin, '2 revisions wait for the final editor');
        foreach ($this->others(Role::FinalEditor) as $person) {
            $this->assertNoLine($person, 'wait for the final editor');
        }
        $this->assertNoLine($this->team, 'wait for the final editor');
    }

    // The reviewer

    public function test_a_reviewer_sees_only_their_own_open_reviews(): void
    {
        $this->assertNoLine($this->reviewer, 'reviews wait for you');
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertLine($this->reviewer, '1 review waits for you');
        $second = $this->submitted();
        SubmissionReview::factory()->create(['submission_id' => $second->id, 'reviewer_id' => $this->reviewer->id]);
        // Another reviewer's rows, a finished row and a handed-back row are not counted.
        $other = User::factory()->withRoles(Role::Reviewer)->create();
        SubmissionReview::factory()->create(['submission_id' => $second->id, 'reviewer_id' => $other->id]);
        $done = $this->submitted();
        SubmissionReview::factory()->done()->create(['submission_id' => $done->id, 'reviewer_id' => $this->reviewer->id]);
        $back = $this->submitted();
        SubmissionReview::factory()->conflict()->create(['submission_id' => $back->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertLine($this->reviewer, '2 reviews wait for you');
        $this->assertLine($this->reviewer, 'Owner: Reviewer');
        $this->assertLine($other, '1 review waits for you');
    }

    public function test_the_review_line_is_not_shown_to_other_roles_and_not_for_a_decided_submission(): void
    {
        $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        foreach ($this->others(Role::Reviewer) as $person) {
            $this->assertNoLine($person, 'reviews wait for you');
            $this->assertNoLine($person, 'review waits for you');
        }
        // A team member or final editor sees the line only when they hold the role Reviewer and have a row.
        $this->assertNoLine($this->team, 'review waits for you');
        $this->assertNoLine($this->admin, 'review waits for you');
        SubmissionDecision::factory()->create(['submission_id' => $this->submission->id]);
        $this->assertNoLine($this->reviewer, 'review waits for you');
        $this->assertSame(SubmissionReview::OPEN, $row->fresh()->status);
    }

    public function test_a_reviewer_who_ended_the_membership_or_lost_the_role_sees_nothing(): void
    {
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertLine($this->reviewer, '1 review waits for you');
        $this->reviewer->forceFill(['membership_end_requested_at' => now()])->save();
        $this->assertNoLine($this->reviewer, 'review waits for you');
    }

    // The conference and the switch

    public function test_nothing_shows_while_the_switch_is_off_or_the_conference_is_not_upcoming(): void
    {
        $this->finished();
        $this->saved('accept', $this->submitted());
        $this->submitted(['status' => Submission::REVISED]);
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $pieces = ['no reviewers yet', 'a new reviewer', 'saved but not sent', 'waits for a decision', 'wait for a decision', 'waits for the final editor', 'wait for the final editor', 'review waits for you', 'reviews wait for you'];
        $this->assertLine($this->admin, 'saved but not sent');
        $this->assertLine($this->reviewer, 'review waits for you');

        $this->conference->forceFill(['submissions_on_platform' => false])->save();
        foreach ([$this->admin, $this->team, $this->editor, $this->reviewer] as $person) {
            $page = $this->overview($person);
            foreach ($pieces as $piece) {
                $this->assertStringNotContainsString($piece, $page);
            }
        }

        $this->conference->forceFill(['submissions_on_platform' => true, 'status' => Conference::DRAFT])->save();
        $this->assertNoLine($this->admin, 'saved but not sent');
        $this->conference->forceFill(['status' => 'past'])->save();
        $this->assertNoLine($this->admin, 'saved but not sent');
    }

    public function test_a_line_about_one_conference_opens_its_list_and_one_about_several_opens_the_tab(): void
    {
        $this->assertStringContainsString('href="'.url('/admin/conference/ernc28/submissions').'"', $this->overview($this->team));
        $other = Conference::factory()->upcoming()->create(['slug' => 'ernc29', 'name' => 'ERNC29', 'submissions_on_platform' => true]);
        Submission::factory()->create(['conference_id' => $other->id]);
        $page = $this->overview($this->team);
        $this->assertStringContainsString('2 submissions have no reviewers yet', $page);
        $this->assertStringNotContainsString('href="'.url('/admin/conference/ernc28/submissions').'"', $page);
        $this->assertStringContainsString('href="'.url('/admin/conference').'"', $page);
    }

    public function test_one_finished_review_and_one_handed_back_place_show_no_line_and_three_lost_places_count_two(): void
    {
        $this->finished();
        SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertNoLine($this->team, 'a new reviewer');
        $this->assertNoLine($this->team, 'no reviewers yet');

        $three = $this->submitted();
        foreach (range(1, 3) as $i) {
            SubmissionReview::factory()->conflict()->create(['submission_id' => $three->id, 'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id]);
        }
        $this->assertLine($this->team, '2 places need a new reviewer');
    }

    public function test_a_declared_conflict_on_a_revised_submission_hides_the_revisions_line_from_the_final_editor_only(): void
    {
        $this->submitted(['status' => Submission::REVISED, 'editor_conflict' => true]);
        $this->assertNoLine($this->editor, 'waits for the final editor');
        $this->assertLine($this->admin, '1 submission waits for a decision by an admin, because the final editor has a conflict of interest');
    }

    public function test_own_submissions_are_left_out_of_the_places_and_revisions_lines_and_a_reviewers_own_by_address_only(): void
    {
        $this->submission->delete();
        $handBack = $this->submitted(['user_id' => $this->team->id, 'email' => $this->team->email]);
        SubmissionReview::factory()->conflict()->create(['submission_id' => $handBack->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertNoLine($this->team, 'a new reviewer');
        $this->assertLine($this->admin, '1 place needs a new reviewer');

        $this->submitted(['status' => Submission::REVISED, 'email' => $this->editor->email]);
        $this->assertNoLine($this->editor, 'waits for the final editor');
        $this->assertLine($this->admin, '1 submission waits for a decision by an admin, because the final editor has a conflict of interest');

        $mine = $this->submitted(['email' => strtoupper($this->reviewer->email)]);
        DB::table('submissions')->where('id', $mine->id)->update(['email' => strtoupper($this->reviewer->email)]);
        SubmissionReview::factory()->create(['submission_id' => $mine->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertNoLine($this->reviewer, 'review waits for you');
    }

    public function test_a_reviewer_who_lost_the_role_gets_no_line(): void
    {
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertLine($this->reviewer, '1 review waits for you');
        UserRole::query()->where('user_id', $this->reviewer->id)->where('role', Role::Reviewer->value)->delete();
        // Another role keeps the admin area open, so that the page itself can be read.
        User::find($this->reviewer->id)->giveRole(Role::Editor);
        $this->assertNoLine(User::find($this->reviewer->id), 'review waits for you');
    }

    // Own submissions and conflicts

    public function test_a_persons_own_submission_is_never_counted_for_them(): void
    {
        $this->submission->delete();
        $own = $this->submitted(['user_id' => $this->team->id, 'email' => $this->team->email]);
        $this->assertNoLine($this->team, 'no reviewers yet');
        // By address in any case, without a link to the account.
        $own->forceFill(['user_id' => null, 'email' => strtoupper($this->team->email)])->save();
        DB::table('submissions')->where('id', $own->id)->update(['email' => strtoupper($this->team->email)]);
        $this->assertNoLine($this->team, 'no reviewers yet');
        $this->assertLine($this->admin, '1 submission has no reviewers yet');

        // The same for every other line: the final editor's own submission, by address in any case, and a reviewer's own.
        $mine = $this->submitted(['email' => strtoupper($this->editor->email)]);
        DB::table('submissions')->where('id', $mine->id)->update(['email' => strtoupper($this->editor->email)]);
        $this->finished($mine);
        $this->saved('accept', $mine);
        $this->assertNoLine($this->editor, 'saved but not sent');
        $this->assertNoLine($this->editor, 'wait for a decision');
        $this->assertNoLine($this->editor, 'waits for a decision');
        $this->assertLine($this->admin, '1 decision is saved but not sent to the author');
        $undecided = $this->submitted(['email' => strtoupper($this->editor->email)]);
        DB::table('submissions')->where('id', $undecided->id)->update(['email' => strtoupper($this->editor->email)]);
        $this->finished($undecided);
        $this->assertLine($this->admin, '1 submission waits for a decision by an admin, because the final editor has a conflict of interest');
        $this->assertNoLine($this->editor, 'waits for a decision');
        $theirs = $this->submitted(['user_id' => $this->reviewer->id]);
        SubmissionReview::factory()->create(['submission_id' => $theirs->id, 'reviewer_id' => $this->reviewer->id]);
        $this->assertNoLine($this->reviewer, 'review waits for you');
    }

    public function test_a_declared_editor_conflict_hides_the_submission_from_the_final_editor_but_not_from_an_admin(): void
    {
        $this->finished();
        $this->saved();
        $this->submission->forceFill(['editor_conflict' => true])->save();
        $this->assertNoLine($this->editor, 'waits for a decision');
        $this->assertNoLine($this->editor, 'saved but not sent');
        $this->assertLine($this->admin, 'saved but not sent');
        // A submission waiting for its decision with a declared conflict is not counted for the editor either, and is for an admin.
        $waiting = $this->submitted(['editor_conflict' => true]);
        $this->finished($waiting);
        $this->assertNoLine($this->editor, 'waits for a decision');
        $this->assertLine($this->admin, '1 submission waits for a decision by an admin, because the final editor has a conflict of interest');
        // An admin who also holds the final editor role is held to the same rule.
        $both = User::factory()->withRoles(Role::Admin, Role::FinalEditor)->create();
        $this->assertNoLine($both, 'saved but not sent');
        // The team has no decision lines at all, so it cannot read a hidden row either.
        $this->assertNoLine($this->team, 'saved but not sent');
    }

    public function test_no_title_name_or_address_reaches_the_overview(): void
    {
        $this->finished();
        $this->saved();
        $page = $this->overview($this->admin);
        $this->assertStringContainsString('saved but not sent', $page);
        foreach (['Zebrafish', 'Gwendolyn', 'Marsh-Quill', 'gwendolyn.secret', $this->submission->reference] as $secret) {
            $this->assertStringNotContainsString($secret, $page);
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_submissions(): void
    {
        $this->finished();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get('/admin')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $this->overview($this->admin);
        $few = $count();
        foreach (range(1, 6) as $i) {
            $row = $this->submitted();
            $this->finished($row);
            $this->saved('accept', $row);
            SubmissionReview::factory()->conflict()->create(['submission_id' => $this->submitted()->id, 'reviewer_id' => $this->reviewer->id]);
        }
        $this->assertSame($few, $count());
    }
}
