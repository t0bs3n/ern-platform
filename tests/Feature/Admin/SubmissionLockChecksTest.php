<?php

namespace Tests\Feature\Admin;

use App\Conference\DecisionSender;
use App\Conference\FinalDecisionException;
use App\Conference\OwnReview;
use App\Conference\ReviewerAssignmentException;
use App\Conference\SubmissionContact;
use App\Conference\SubmissionContactRefused;
use App\Conference\SubmissionDeleter;
use App\Models\Submission;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/**
 * R1-69: the second check, inside the lock. The page was open while a role was taken away or the submission became the person's
 * own, so the classes are called directly: the check of the route is not in the way.
 */
class SubmissionLockChecksTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
    }

    /** The person keeps the roles that were read before; the database has none any more. */
    private function loseRoles(User $person): void
    {
        $person->load('roles');
        UserRole::query()->where('user_id', $person->id)->delete();
    }

    private function makeOwn(User $person): void
    {
        $this->submission->forceFill(['user_id' => $person->id])->save();
    }

    private function refused(callable $call): SubmissionContactRefused
    {
        try {
            $call();
        } catch (SubmissionContactRefused $e) {
            return $e;
        }
        $this->fail('It was not refused.');
    }

    public function test_a_review_is_refused_after_the_role_is_gone_and_for_the_own_submission(): void
    {
        foreach (['loseRoles', 'makeOwn'] as $change) {
            $review = $this->openReview();
            $reviewer = $review->reviewer;
            $this->{$change}($reviewer);
            foreach ([fn () => app(OwnReview::class)->save($review, $reviewer, 'accept', 'An invented text.'), fn () => app(OwnReview::class)->handBack($review, $reviewer)] as $call) {
                try {
                    $call();
                    $this->fail($change.' was not refused.');
                } catch (ReviewerAssignmentException $e) {
                    $this->assertTrue($e->missing);
                }
            }
            $this->assertSame('open', $review->fresh()->status);
        }
    }

    public function test_deleting_is_refused_after_the_role_is_gone_and_for_the_own_submission(): void
    {
        $this->makeOwn($this->admin);
        $this->assertSame(403, $this->refused(fn () => SubmissionDeleter::delete($this->submission, $this->admin))->abort);
        $this->submission->forceFill(['user_id' => null])->save();
        $this->loseRoles($this->admin);
        $this->assertSame(403, $this->refused(fn () => SubmissionDeleter::delete($this->submission, $this->admin))->abort);

        $this->assertNotNull(Submission::find($this->submission->id));
    }

    public function test_contact_changes_are_refused_after_the_role_is_gone_and_for_the_own_submission(): void
    {
        $hash = SubmissionContact::contactHash($this->submission->author_name, $this->submission->email);
        $calls = [
            fn () => SubmissionContact::renewLink($this->submission, $this->admin),
            fn () => SubmissionContact::changeContact($this->submission, 'Another Name', 'another@example.org', $hash, $this->admin),
        ];
        $before = $this->submission->fresh()->getAttributes();
        $this->makeOwn($this->admin);
        foreach ($calls as $call) {
            $this->assertSame(403, $this->refused($call)->abort);
        }
        $this->submission->forceFill(['user_id' => null])->save();
        $this->loseRoles($this->admin);
        foreach ($calls as $call) {
            $this->assertSame(403, $this->refused($call)->abort);
        }

        foreach (['author_name', 'email', 'token_hash'] as $column) {
            $this->assertSame($before[$column], $this->submission->fresh()->getAttributes()[$column], $column);
        }
        Mail::assertNothingSent();
    }

    public function test_sending_all_decisions_is_refused_after_the_role_is_gone(): void
    {
        $this->finished();
        $this->save()->assertSessionHasNoErrors();
        $this->loseRoles($this->editor);

        try {
            app(DecisionSender::class)->markAll($this->conference, $this->editor);
            $this->fail('It was not refused.');
        } catch (FinalDecisionException) {
            $this->assertDatabaseHas('submission_decisions', ['submission_id' => $this->submission->id, 'send_requested_at' => null]);
        }
    }
}
