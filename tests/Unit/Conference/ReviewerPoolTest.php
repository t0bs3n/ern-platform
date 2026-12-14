<?php

namespace Tests\Unit\Conference;

use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R5-08: "can review" is one rule, asked in PHP and of the database, and the pool of one submission. */
class ReviewerPoolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
    }

    /** @return array<string, User> */
    private function members(): array
    {
        $ended = User::factory()->withRoles(Role::Reviewer)->create();
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $leaving = User::factory()->withRoles(Role::Reviewer)->create();
        $leaving->forceFill(['membership_end_requested_at' => now()])->save();

        return [
            'reviewer' => User::factory()->withRoles(Role::Reviewer)->create(),
            'unapproved reviewer' => User::factory()->unapproved()->withRoles(Role::Reviewer)->create(),
            'ended reviewer' => $ended,
            'reviewer who asked to end' => $leaving,
            'member' => User::factory()->create(),
            'admin' => User::factory()->withRoles(Role::Admin)->create(),
            'team' => User::factory()->withRoles(Role::ConferenceTeam)->create(),
            'team and reviewer' => User::factory()->withRoles(Role::ConferenceTeam, Role::Reviewer)->create(),
        ];
    }

    public function test_can_review_and_the_query_constraint_agree(): void
    {
        $members = $this->members();
        $expected = ['reviewer', 'team and reviewer'];

        $byQuery = SubmissionConflicts::reviewers(User::query())->pluck('id')->all();
        foreach ($members as $name => $user) {
            $fresh = User::with('roles')->find($user->id);
            $this->assertSame(in_array($name, $expected, true), SubmissionConflicts::canReview($fresh), 'canReview: '.$name);
            $this->assertSame(in_array($name, $expected, true), in_array($user->id, $byQuery, true), 'query: '.$name);
        }
    }

    public function test_the_pool_leaves_out_the_author_anyone_with_a_row_and_is_ordered_by_name(): void
    {
        $submission = Submission::factory()->create();
        $zed = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Zed', 'last_name' => 'Aardvark']);
        $amy = User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Amy', 'last_name' => 'Zebra']);
        $author = User::factory()->withRoles(Role::Reviewer)->create(['email' => 'Writer@Example.org', 'first_name' => 'Wim', 'last_name' => 'Middleton']);
        $byAddress = Submission::factory()->create(['email' => 'writer@example.org']);
        $asked = User::factory()->withRoles(Role::Reviewer)->create();
        $declared = User::factory()->withRoles(Role::Reviewer)->create();
        SubmissionReview::factory()->create(['submission_id' => $submission->id, 'reviewer_id' => $asked->id]);
        SubmissionReview::factory()->conflict()->create(['submission_id' => $submission->id, 'reviewer_id' => $declared->id]);
        // A row on another submission changes nothing.
        SubmissionReview::factory()->create(['submission_id' => Submission::factory()->create()->id, 'reviewer_id' => $zed->id]);

        $this->assertSame([$zed->id, $author->id, $amy->id], SubmissionConflicts::reviewerPool($submission)->pluck('users.id')->all());
        $this->assertNotContains($author->id, SubmissionConflicts::reviewerPool($byAddress)->pluck('users.id')->all());
        $linked = Submission::factory()->forUser($zed)->create(['email' => 'nobody@example.org']);
        $this->assertNotContains($zed->id, SubmissionConflicts::reviewerPool($linked)->pluck('users.id')->all());
    }
}
