<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Mail\ReviewRequested;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R5-08: the e-mail to a reviewer is a fixed text. It names the conference and links to "My reviews", and nothing else. */
class ReviewRequestedMailTest extends TestCase
{
    use RefreshDatabase;

    private const TITLE = 'Zebrafish Quokka Wombat Title';

    private Submission $submission;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
        $conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $this->submission = Submission::factory()->create([
            'conference_id' => $conference->id, 'title' => self::TITLE.' <script>alert(1)</script>', 'author_name' => 'Gwendolyn Marsh-Quill',
            'affiliation' => 'Thistledown Polytechnic (example)', 'strand' => 'Unusual Strand Name',
        ]);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    private function reviewer(string $first = 'Rita'): User
    {
        return User::factory()->withRoles(Role::Reviewer)->create(['first_name' => $first, 'last_name' => 'Reviewer']);
    }

    /** @param  list<User>  $people */
    private function assign(array $people): TestResponse
    {
        return $this->actingAs($this->team)->post('/admin/conference/ernc28/submissions/'.$this->submission->id.'/reviewers', ['reviewers' => array_map(fn (User $p) => (string) $p->id, $people)]);
    }

    public function test_each_new_reviewer_gets_one_email_at_their_account_address(): void
    {
        Mail::fake();
        $one = $this->reviewer('Anna');
        $two = $this->reviewer('Bo');

        $this->assign([$one, $two])->assertSessionHasNoErrors();

        Mail::assertSentCount(2);
        Mail::assertSent(ReviewRequested::class, fn (ReviewRequested $mail) => $mail->hasTo($one->email) && ! $mail->hasTo($two->email));
        Mail::assertSent(ReviewRequested::class, fn (ReviewRequested $mail) => $mail->hasTo($two->email) && ! $mail->hasTo($one->email));
        Mail::assertNothingQueued();
        // A bare address, no display name.
        Mail::assertSent(ReviewRequested::class, fn (ReviewRequested $mail) => $mail->hasTo($one->email) && $mail->to[0]['name'] === null);
    }

    public function test_the_email_holds_no_title_reference_author_or_institution(): void
    {
        Mail::fake();
        $other = $this->reviewer('Bo');
        $person = $this->reviewer('Anna');

        $this->assign([$person, $other]);

        Mail::assertSent(ReviewRequested::class, function (ReviewRequested $mail) use ($person, $other) {
            $mail->assertSeeInHtml('ERNC28');
            $mail->assertSeeInText('ERNC28');
            foreach (['html' => $mail->render(), 'text' => view($mail->content()->text, ['conference' => $mail->conference, 'link' => $mail->link])->render()] as $version => $body) {
                foreach ([self::TITLE, '<script>', 'alert(1)', $this->submission->reference, 'Gwendolyn', 'Marsh-Quill', 'Thistledown', 'Unusual Strand', $this->submission->author_name, $this->submission->email, $person->full_name, $other->full_name, $other->email] as $secret) {
                    $this->assertStringNotContainsString($secret, $body, $version.' version holds '.$secret);
                }
            }

            return true;
        });
    }

    public function test_the_link_in_the_email_is_the_named_route(): void
    {
        Mail::fake();

        $this->assign([$this->reviewer('Anna')])->assertSessionHasNoErrors();

        Mail::assertSent(ReviewRequested::class, fn (ReviewRequested $mail) => $mail->link === route('admin.conference.reviews.index') && $mail->link === url('/admin/conference/reviews'));
    }

    public function test_the_email_links_to_my_reviews(): void
    {
        $mail = new ReviewRequested('ERNC28', url('/admin/conference/reviews'));

        $this->assertSame('ERNC28: please review an abstract', $mail->envelope()->subject);
        $mail->assertSeeInHtml('You have been asked to review an abstract for ERNC28.');
        $mail->assertSeeInText('You have been asked to review an abstract for ERNC28.');
        $mail->assertSeeInText('Sign in and open My reviews to read it:');
        $mail->assertSeeInText(url('/admin/conference/reviews'));
        $mail->assertSeeInHtml('href="'.url('/admin/conference/reviews').'"', false);
        $mail->assertSeeInText('If you cannot review it, for example because of a conflict of interest, you can hand it back on that page.');
        $mail->assertSeeInText('Esports Research Network');
        $this->assertStringNotContainsString('token', $mail->link);
        $this->assertStringNotContainsString('?', $mail->link);
        $this->assertStringNotContainsString('—', $mail->render());
    }

    public function test_the_conference_name_is_escaped(): void
    {
        $mail = new ReviewRequested('A <b>name</b>', url('/admin/conference/reviews'));

        $this->assertStringNotContainsString('<b>name</b>', $mail->render());
    }

    public function test_no_email_is_sent_when_the_assignment_is_refused(): void
    {
        Mail::fake();
        $plain = User::factory()->create();

        $this->assign([$plain])->assertSessionHasErrors('reviewers');
        $this->actingAs($this->team)->post('/admin/conference/ernc28/submissions/'.$this->submission->id.'/reviewers', [])->assertSessionHasErrors('reviewers');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_mail_failure_keeps_the_assignment_and_logs_ids_only(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('The server refused rita.reviewer@example.test'));
        $person = $this->reviewer();

        $this->assign([$person])->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertSame(1, SubmissionReview::count());
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
            $this->assertSame('A review request could not be sent.', $message);
            $this->assertSame(['submission' => $this->submission->id, 'kind' => 'review_requested', 'error' => \RuntimeException::class], $context);
            $this->assertStringNotContainsString('@', $message.json_encode($context));

            return true;
        });
    }

    public function test_removing_sends_nothing(): void
    {
        Mail::fake();
        $row = SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => $this->reviewer()->id]);

        $this->actingAs($this->team)->delete('/admin/conference/ernc28/submissions/'.$this->submission->id.'/reviewers/'.$row->id)->assertSessionHasNoErrors();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
