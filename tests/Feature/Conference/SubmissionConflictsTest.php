<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R5-02: whose own submission it is. */
class SubmissionConflictsTest extends TestCase
{
    use RefreshDatabase;

    public function test_own_by_account(): void
    {
        $user = User::factory()->create(['email' => 'someone@example.test']);
        $submission = Submission::factory()->forUser($user)->create(['email' => 'other@example.org']);

        $this->assertTrue(SubmissionConflicts::isOwn($user, $submission));
    }

    public function test_own_by_address_in_any_case(): void
    {
        $user = User::factory()->create(['email' => 'Mixed.Case@Example.test']);
        $submission = Submission::factory()->create(['email' => ' mixed.CASE@example.TEST ']);

        $this->assertSame('mixed.case@example.test', $submission->email);
        $this->assertTrue(SubmissionConflicts::isOwn($user, $submission));
    }

    public function test_not_own_for_another_person(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->assertFalse(SubmissionConflicts::isOwn($user, Submission::factory()->forUser($other)->create()));
        $this->assertFalse(SubmissionConflicts::isOwn($user, Submission::factory()->create()));
    }

    public function test_an_empty_address_never_matches(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['email' => ''])->save();
        $submission = Submission::factory()->create();
        $submission->forceFill(['email' => ''])->save();

        $this->assertFalse(SubmissionConflicts::isOwn($user, $submission));
        $this->assertSame(0, SubmissionConflicts::ownedBy($user)->count());
    }

    public function test_owned_by_lists_both_kinds(): void
    {
        $user = User::factory()->create(['email' => 'me@example.test']);
        $byAccount = Submission::factory()->forUser($user)->create(['email' => 'elsewhere@example.org']);
        $byAddress = Submission::factory()->create(['email' => 'ME@example.test']);
        Submission::factory()->create();
        Submission::factory()->forUser(User::factory()->create())->create();

        $this->assertEqualsCanonicalizing([$byAccount->id, $byAddress->id], SubmissionConflicts::ownedBy($user)->pluck('id')->all());
    }

    public function test_an_admin_has_no_exception(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin.person@example.test']);
        $submission = Submission::factory()->create(['email' => 'admin.person@example.test']);

        $this->assertTrue(SubmissionConflicts::isOwn($admin, $submission));
    }

    public function test_owned_by_is_empty_for_an_unsaved_user(): void
    {
        Submission::factory()->draft()->create();
        $submission = Submission::factory()->create();
        $submission->forceFill(['user_id' => null])->save();

        $this->assertSame(0, SubmissionConflicts::ownedBy(new User)->count());
        $this->assertFalse(SubmissionConflicts::isOwn(new User, $submission));
    }

    public function test_a_submission_without_an_account_can_be_given_to_every_reviewer(): void
    {
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $submission = Submission::factory()->create(['user_id' => null, 'email' => 'guest@example.test']);

        $this->assertSame([$reviewer->id], SubmissionConflicts::reviewerPool($submission)->pluck('id')->all());
    }
}
