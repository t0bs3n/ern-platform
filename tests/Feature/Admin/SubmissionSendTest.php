<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\FinalDecision;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R5-11: "Send to the author" for one submission. Time is pinned (1 December 2028, 13:00 in Berlin). */
class SubmissionSendTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    private const OLD_TOKEN = 'OldTokenOldTokenOldTokenOldTokenOldTokenOldToken';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->finished();
        $this->submission->forceFill(['token_hash' => hash('sha256', self::OLD_TOKEN)])->save();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    private function send(?User $by = null, ?Submission $submission = null, ?int $seen = null)
    {
        return $this->actingAs($by ?? $this->editor)->post($this->sendUrl($submission), ['decision' => $seen ?? SubmissionDecision::query()->where('submission_id', ($submission ?? $this->submission)->id)->latest('id')->value('id')]);
    }

    public function test_sending_makes_a_new_link_and_the_old_one_stops(): void
    {
        $this->saved('accept');
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();

        $this->send()->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors()->assertSessionHas('status', 'Sent to the corresponding author.');

        $token = $this->tokenOf();
        $this->assertNotNull($token);
        $this->assertNotSame(self::OLD_TOKEN, $token);
        $this->assertSame(hash('sha256', $token), $this->submission->fresh()->token_hash);
        $this->get('/submissions/'.$token)->assertOk()->assertSee('<strong>Accepted</strong>', false);
        $this->get('/submissions/'.self::OLD_TOKEN)->assertNotFound()->assertSee('This link does not work anymore.');
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function results(): array
    {
        return [
            'accept' => ['accept', Submission::ACCEPTED, null],
            'revise' => ['revise', Submission::REVISING, '2029-01-15'],
            'reject' => ['reject', Submission::REJECTED, null],
        ];
    }

    #[DataProvider('results')]
    public function test_the_status_the_time_and_the_stored_date_follow_the_result(string $result, string $status, ?string $due): void
    {
        $row = $this->saved($result);

        $this->send()->assertSessionHasNoErrors();

        $this->assertSame($status, $this->submission->fresh()->status);
        $row = $row->fresh();
        $this->assertSame('2028-12-01 12:00:00', $row->sent_at->format('Y-m-d H:i:s'));
        $this->assertSame($due, $row->revisions_due_on?->format('Y-m-d'));
        $this->assertSame(0, $row->send_failures);
    }

    public function test_one_sent_line_with_ids_only(): void
    {
        $this->saved('reject', null, ['feedback' => 'Secret Okapi words.']);

        $this->send()->assertSessionHasNoErrors();

        $line = ContentLog::sole();
        $this->assertSame(['submission', 'sent', $this->editor->id, $this->submission->id], [$line->kind, $line->action, $line->actor_id, $line->item_id]);
        $this->assertSame('Sent the decision of submission '.$this->submission->id.' to its author', LogLines::describe('content', $line));
        $this->assertStringNotContainsString('Okapi', json_encode($line->toArray()));
    }

    public function test_the_e_mail_goes_at_once_to_the_bare_stored_address_and_nothing_is_queued(): void
    {
        Queue::fake();
        $this->saved('revise');

        $this->send($this->admin)->assertSessionHasNoErrors();

        $this->assertCount(1, $this->transport->messages);
        $message = $this->transport->messages[0];
        $this->assertSame(['gwendolyn.secret@example.org'], $message['recipients']);
        $this->assertSame(['gwendolyn.secret@example.org'], $message['to']);
        $this->assertSame([''], $message['to_names']);
        $this->assertSame([[], []], [$message['cc'], $message['bcc']]);
        $this->assertSame('ERNC28: decision on your abstract '.$this->submission->reference, $message['subject']);
        $this->assertStringContainsString('Decision: Revisions requested. The revised abstract is due on 15 January 2029.', $message['text']);
        Queue::assertNothingPushed();
        $this->assertSame($this->admin->id, ContentLog::sole()->actor_id);
    }

    public function test_a_mail_failure_changes_nothing_and_says_so(): void
    {
        $row = $this->saved('accept');
        $before = $this->submission->fresh()->token_hash;
        $this->transport->failure = fn (string $to) => new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 '.$to.' refused".', 550);

        $this->actingAs($this->editor)->followingRedirects()->post($this->sendUrl(), ['decision' => SubmissionDecision::sole()->id])->assertOk()
            ->assertSee('The e-mail could not be sent. Nothing was changed. Please try again later.');

        $fresh = $this->submission->fresh();
        $this->assertSame($before, $fresh->token_hash);
        $this->assertSame(Submission::SUBMITTED, $fresh->status);
        $this->assertNull($row->fresh()->sent_at);
        $this->assertSame(0, ContentLog::count());
        $this->assertSame([], $this->transport->messages);
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();

        // Only the class of the error is logged, never the address or the answer of the server.
        $warning = collect($this->logged)->first(fn (array $line) => $line[1] === 'A decision could not be sent.');
        $this->assertNotNull($warning);
        $this->assertSame(TransportException::class, $warning[2]['error']);
        $this->assertStringNotContainsString('example.org', json_encode($this->logged));

        // And it can be sent when the server works again.
        $this->transport->failure = null;
        $this->send()->assertSessionHasNoErrors();
        $this->assertSame(Submission::ACCEPTED, $this->submission->fresh()->status);
    }

    public function test_a_passed_date_is_refused_and_today_is_not(): void
    {
        $this->saved('revise');
        $this->conference->forceFill(['revisions_due_on' => '2028-11-30'])->save();

        $this->send()->assertSessionHasErrors(['decision' => 'Set a date for revised abstracts of today or later in the conference first.']);
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());

        $this->conference->forceFill(['revisions_due_on' => '2028-12-01'])->save();
        $this->send()->assertSessionHasNoErrors();
        $this->assertSame(Submission::REVISING, $this->submission->fresh()->status);
    }

    public function test_a_missing_date_is_refused(): void
    {
        $this->saved('revise');
        $this->conference->forceFill(['revisions_due_on' => null])->save();

        $this->send()->assertSessionHasErrors(['decision' => 'Set a date for revised abstracts of today or later in the conference first.']);
    }

    public function test_the_date_is_judged_in_the_conference_zone(): void
    {
        // 23:30 UTC on 1 December is 00:30 on 2 December in Berlin: the 1st has passed there.
        $this->travelTo('2028-12-01 23:30:00');
        $this->saved('revise');
        $this->conference->forceFill(['revisions_due_on' => '2028-12-01'])->save();

        $this->send()->assertSessionHasErrors(['decision' => 'Set a date for revised abstracts of today or later in the conference first.']);

        $this->conference->forceFill(['revisions_due_on' => '2028-12-02'])->save();
        $this->send()->assertSessionHasNoErrors();
        $this->assertSame(Submission::REVISING, $this->submission->fresh()->status);
    }

    public function test_the_date_does_not_matter_for_acceptance_or_rejection(): void
    {
        $this->conference->forceFill(['revisions_due_on' => '2020-01-01'])->save();
        $this->saved('accept');

        $this->send()->assertSessionHasNoErrors();

        $this->assertSame(Submission::ACCEPTED, $this->submission->fresh()->status);
        $this->assertNull(SubmissionDecision::sole()->revisions_due_on);
    }

    public function test_a_second_press_says_sent_already_and_sends_one_e_mail(): void
    {
        $this->saved('accept');

        $this->send()->assertSessionHasNoErrors();
        $this->send()->assertRedirect($this->base().'#decision')->assertSessionHasNoErrors()->assertSessionHas('status', 'This decision was sent already.');

        $this->assertCount(1, $this->transport->messages);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_nothing_saved_says_so(): void
    {
        $this->send()->assertSessionHasErrors(['decision' => 'There is no saved decision to send.']);

        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_stale_press_in_round_two_without_a_decision_says_nothing_is_saved(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISED])->save();
        SubmissionDecision::factory()->result('revise')->sent()->create(['submission_id' => $this->submission->id]);

        $this->send()->assertSessionHasErrors(['decision' => 'There is no saved decision to send.']);
    }

    public function test_round_two_is_sent_like_round_one(): void
    {
        $this->submission->forceFill(['status' => Submission::REVISED])->save();
        $first = SubmissionDecision::factory()->result('revise')->sent()->create(['submission_id' => $this->submission->id, 'feedback' => 'First round.']);
        $second = $this->saved('accept', null, ['round' => 2, 'feedback' => 'Second round.']);

        $this->send()->assertSessionHasNoErrors();

        $this->assertSame(Submission::ACCEPTED, $this->submission->fresh()->status);
        $this->assertNotNull($second->fresh()->sent_at);
        $this->assertSame('First round.', $first->fresh()->feedback);
        $html = $this->page();
        $this->assertStringContainsString('“Acceptance subject to revisions” sent to the corresponding author', $html);
        $this->assertStringContainsString('“Acceptance” sent to the corresponding author', $html);
    }

    public function test_the_history_and_the_box_show_the_stored_due_date_not_the_conferences_new_one(): void
    {
        $this->saved('revise');
        $this->send()->assertSessionHasNoErrors();
        $this->conference->forceFill(['revisions_due_on' => '2029-02-20'])->save();

        $html = $this->page();

        $this->assertStringContainsString('What the author received', $html);
        $this->assertStringContainsString('The revised abstract is due on 15 January 2029.', $html);
        $this->assertStringNotContainsString('20 February 2029', $html);
        $this->assertStringContainsString('1 December 2028: “Acceptance subject to revisions” sent to the corresponding author', $html);
        $this->assertStringContainsString('sent on 1 December 2028', $html);
        $this->assertStringNotContainsString('Send to the author', $html);
        $this->assertStringNotContainsString('Change the decision', $html);
    }

    public function test_the_token_is_nowhere_but_the_e_mail(): void
    {
        $this->saved('accept');

        $page = $this->actingAs($this->editor)->followingRedirects()->post($this->sendUrl(), ['decision' => SubmissionDecision::sole()->id])->assertOk()->getContent();

        $token = $this->tokenOf();
        $this->assertNotNull($token);
        $everything = json_encode([
            'session' => session()->all(), 'log' => $this->logged, 'content' => ContentLog::all()->toArray(), 'decisions' => DB::table('submission_decisions')->get()->all(),
            'submissions' => DB::table('submissions')->get()->all(), 'jobs' => DB::table('jobs')->get()->all(), 'failed' => DB::table('failed_jobs')->get()->all(),
        ]);
        $this->assertStringNotContainsString($token, $everything);
        $this->assertStringNotContainsString($token, $page);
    }

    public function test_the_button_shows_for_a_saved_decision_and_the_state_says_waiting_when_marked(): void
    {
        $row = $this->saved('accept');

        $html = $this->page();
        $this->assertStringContainsString('Send to the author', $html);
        $this->assertStringContainsString('saved, not sent yet', $html);

        $row->forceFill(['send_requested_at' => now(), 'send_requested_by' => $this->editor->id])->save();
        $html = $this->page();
        $this->assertStringContainsString('waiting to be sent', $html);
        $this->assertStringContainsString('Send to the author', $html);
    }

    public function test_a_press_while_waiting_sends_now_and_the_job_then_skips_the_row(): void
    {
        $row = $this->saved('accept');
        $row->forceFill(['send_requested_at' => now(), 'send_requested_by' => $this->editor->id])->save();

        $this->send()->assertSessionHasNoErrors();
        $this->artisan('ern:send-decisions')->assertSuccessful();

        $this->assertCount(1, $this->transport->messages);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_a_decision_nobody_saw_on_this_page_is_not_sent(): void
    {
        $row = $this->saved('reject');

        // The page showed another decision, which was changed meanwhile; or it does not say which one.
        foreach ([$row->id + 1, 0] as $seen) {
            $this->send(null, null, $seen)->assertRedirect($this->base().'#decision')->assertSessionHasErrors(['decision' => FinalDecision::CHANGED]);
        }
        $this->actingAs($this->editor)->post($this->sendUrl())->assertSessionHasErrors(['decision' => FinalDecision::CHANGED]);
        $this->assertNull($row->fresh()->sent_at);

        // The page itself carries the right number, twice: for sending and for changing.
        $html = $this->actingAs($this->editor)->get($this->base())->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, '<input type="hidden" name="decision" value="'.$row->id.'">'));
        $this->send()->assertSessionHasNoErrors();
        $this->assertNotNull($row->fresh()->sent_at);
    }
}
