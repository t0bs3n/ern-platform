<?php

namespace Tests\Feature\Console;

use App\Conference\DecisionSender;
use App\Conference\DecisionSendFailed;
use App\Conference\FinalDecision;
use App\Conference\FinalDecisionException;
use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SystemValue;
use App\Models\User;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use LogicException;
use PDOException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R5-11: the every-minute job that sends the decisions "Send all saved decisions" marked. Time is pinned; no real e-mail. */
class SendDecisionsCommandTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->finished();
        Events::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    /** @return array{int, string} */
    private function runJob(): array
    {
        $code = Artisan::call('ern:send-decisions');

        return [$code, Artisan::output()];
    }

    /** A saved decision of a new submission, marked as waiting (as "Send all" does). @param  array<string, mixed>  $attributes */
    private function waiting(string $result = 'accept', ?string $email = null, array $attributes = []): SubmissionDecision
    {
        $submission = $email === null ? $this->another('author'.(Submission::count() + 1).'@example.org') : $this->another($email);

        return $this->saved($result, $submission, $attributes + ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);
    }

    /** @return list<string> */
    private function addressesSent(): array
    {
        return array_map(fn ($m) => $m['to'][0], $this->transport->messages);
    }

    public function test_a_run_sends_at_most_twenty_and_the_next_run_the_rest(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->waiting();
        }

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame("Decisions: sent 20, could not be sent 0, skipped 0.\n", $out);
        $this->assertCount(20, $this->transport->messages);
        $this->assertSame(5, SubmissionDecision::whereNull('sent_at')->count());

        $this->runJob();
        $this->assertCount(25, $this->transport->messages);
        $this->assertCount(25, array_unique($this->addressesSent()));
        $this->assertSame(25, ContentLog::where('action', 'sent')->count());
    }

    public function test_the_batch_is_clamped_to_one_to_twenty(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->waiting();
        }
        config(['ern.decisions.batch' => 500]);
        $this->runJob();
        $this->assertCount(4, $this->transport->messages);

        for ($i = 0; $i < 3; $i++) {
            $this->waiting();
        }
        config(['ern.decisions.batch' => 0]);
        $this->runJob();
        $this->assertCount(5, $this->transport->messages);
    }

    public function test_the_oldest_mark_goes_first_and_ties_go_by_id(): void
    {
        $late = $this->waiting('accept', 'late@example.org', ['send_requested_at' => '2028-12-01 11:59:00']);
        $early = $this->waiting('accept', 'early@example.org', ['send_requested_at' => '2028-12-01 11:00:00']);
        $tieA = $this->waiting('accept', 'tie-a@example.org', ['send_requested_at' => '2028-12-01 11:30:00']);
        $tieB = $this->waiting('accept', 'tie-b@example.org', ['send_requested_at' => '2028-12-01 11:30:00']);

        $this->runJob();

        $this->assertSame(['early@example.org', 'tie-a@example.org', 'tie-b@example.org', 'late@example.org'], $this->addressesSent());
        $this->assertNotNull($late->fresh()->sent_at);
        $this->assertNotNull($tieB->fresh()->sent_at);
        $this->assertNotNull($early->fresh()->sent_at);
        $this->assertNotNull($tieA->fresh()->sent_at);
    }

    public function test_the_job_sets_status_time_actor_and_a_new_link_for_each_row(): void
    {
        $row = $this->waiting('revise', 'revise.me@example.org', ['send_requested_by' => $this->admin->id]);
        $submission = $row->submission;
        $before = $submission->token_hash;

        $this->runJob();

        $this->assertSame(Submission::REVISING, $submission->fresh()->status);
        $this->assertNotSame($before, $submission->fresh()->token_hash);
        $fresh = $row->fresh();
        $this->assertSame('2028-12-01 12:00:00', $fresh->sent_at->format('Y-m-d H:i:s'));
        $this->assertSame('2029-01-15', $fresh->revisions_due_on->format('Y-m-d'));
        $line = ContentLog::sole();
        $this->assertSame([$this->admin->id, $submission->id, 'sent'], [$line->actor_id, $line->item_id, $line->action]);
        $this->assertSame($submission->fresh()->token_hash, hash('sha256', (string) $this->tokenOf()));
        $this->assertSame(['revise.me@example.org'], $this->transport->messages[0]['to']);
    }

    public function test_the_pause_after_each_e_mail_and_the_time_budget(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->waiting();
        }
        config(['ern.decisions.max_seconds' => 3]);

        [, $out] = $this->runJob();

        // Each pause moves the clock by one second: three e-mails fit in three seconds, then the run stops.
        $this->assertSame("Decisions: sent 3, could not be sent 0, skipped 0.\n", $out);
        Sleep::assertSleptTimes(3);
        Sleep::assertSequence([Sleep::for(1000)->milliseconds(), Sleep::for(1000)->milliseconds(), Sleep::for(1000)->milliseconds()]);
        $this->assertSame(3, SubmissionDecision::whereNull('sent_at')->count());
    }

    public function test_the_pause_is_at_least_200_milliseconds_and_none_follows_the_last_one(): void
    {
        $this->waiting();
        $this->waiting();
        config(['ern.decisions.pause_ms' => 5]);

        $this->runJob();

        Sleep::assertSequence([Sleep::for(200)->milliseconds()]);
    }

    public function test_a_row_is_never_sent_twice_across_runs_and_with_a_button_in_between(): void
    {
        $a = $this->waiting('accept', 'a@example.org');
        $b = $this->waiting('reject', 'b@example.org');
        $c = $this->waiting('accept', 'c@example.org');
        config(['ern.decisions.batch' => 1]);

        $this->runJob();
        // The final editor presses the button for the second row before the job gets to it.
        $this->actingAs($this->editor)->post($this->sendUrl($b->submission), $this->seen($b->submission))->assertSessionHasNoErrors();
        $this->runJob();
        $this->runJob();
        $this->runJob();

        $this->assertSame(['a@example.org', 'b@example.org', 'c@example.org'], $this->addressesSent());
        $this->assertSame(3, ContentLog::where('action', 'sent')->count());
        $this->assertNotNull($a->fresh()->sent_at);
        $this->assertNotNull($c->fresh()->sent_at);
    }

    public function test_a_row_changed_after_the_press_is_not_sent_and_the_new_one_waits(): void
    {
        $row = $this->waiting('accept', 'changed@example.org', ['feedback' => 'Old Quokka feedback.']);
        $submission = $row->submission;
        $this->finished($submission);

        // "Change the decision" deletes the row with its mark; the editor saves another one.
        $this->actingAs($this->editor)->delete($this->base($submission).'/decision', $this->seen($submission))->assertSessionHasNoErrors();
        $this->actingAs($this->editor)->put($this->base($submission).'/decision', ['do' => 'save', 'result' => 'reject', 'feedback' => 'New Okapi feedback.'])->assertSessionHasNoErrors();
        $this->assertNull(SubmissionDecision::where('submission_id', $submission->id)->sole()->send_requested_at);

        [, $out] = $this->runJob();

        $this->assertSame("Decisions: sent 0, could not be sent 0, skipped 0.\n", $out);
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(Submission::SUBMITTED, $submission->fresh()->status);

        // Only a new press of "Send all" sends the new version.
        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHasNoErrors();
        $this->runJob();
        $this->assertSame(['changed@example.org'], $this->addressesSent());
        $this->assertSame(Submission::REJECTED, $submission->fresh()->status);
        $this->assertSame('New Okapi feedback.', SubmissionDecision::where('submission_id', $submission->id)->sole()->feedback);
    }

    public function test_a_row_that_is_no_longer_of_the_current_round_is_unmarked_and_skipped(): void
    {
        $row = $this->waiting('accept', 'stale@example.org');
        $row->submission->forceFill(['status' => Submission::REVISING])->save();

        [, $out] = $this->runJob();

        $this->assertSame("Decisions: sent 0, could not be sent 0, skipped 1.\n", $out);
        $this->assertNull($row->fresh()->send_requested_at);
        $this->assertSame([], $this->transport->messages);
    }

    public function test_a_failure_stops_the_run_keeps_the_row_waiting_and_lists_it_after_three_runs(): void
    {
        $first = $this->waiting('accept', 'first@example.org');
        $broken = $this->waiting('accept', 'broken@example.org');
        $third = $this->waiting('accept', 'third@example.org');
        $brokenTokenBefore = $broken->submission->token_hash;
        $this->transport->failure = fn (string $to) => $to === 'broken@example.org'
            ? new TransportException('Expected response code "250" but got code "421", with message "421 try later for '.$to.'".', 421) : null;

        [, $out] = $this->runJob();

        $this->assertSame("Decisions: sent 1, could not be sent 0, skipped 0. The mail server refused an e-mail: the run stopped.\n", $out);
        $this->assertSame(['first@example.org'], $this->addressesSent());
        $this->assertNotNull($first->fresh()->sent_at);
        $broken = $broken->fresh();
        $this->assertNull($broken->sent_at);
        $this->assertNotNull($broken->send_requested_at);
        $this->assertSame(1, $broken->send_failures);
        $this->assertSame($brokenTokenBefore, $broken->submission->fresh()->token_hash);
        $this->assertSame(Submission::SUBMITTED, $broken->submission->fresh()->status);
        $this->assertNull($third->fresh()->sent_at);
        $this->assertSame(1, ContentLog::count());

        $this->runJob();
        $this->assertSame(2, $broken->fresh()->send_failures);
        $this->assertNotNull($broken->fresh()->send_requested_at);

        $this->runJob();
        $listed = $broken->fresh();
        $this->assertSame(3, $listed->send_failures);
        $this->assertNull($listed->send_requested_at);
        $this->assertNull($listed->send_requested_by);
        $this->assertNull($listed->sent_at);

        // The next run goes on with the third row; the listed one is not asked again.
        $this->runJob();
        $this->assertNotNull($third->fresh()->sent_at);
        $this->assertSame(['first@example.org', 'third@example.org'], $this->addressesSent());
        $this->assertStringNotContainsString('example.org', json_encode($this->logged));
    }

    public function test_send_all_marks_a_listed_row_again_and_the_job_sends_it_when_the_server_works(): void
    {
        $row = $this->waiting('accept', 'later@example.org', ['send_requested_at' => null, 'send_requested_by' => null, 'send_failures' => 3]);

        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHasNoErrors();
        $this->assertSame(0, $row->fresh()->send_failures);
        $this->runJob();

        $this->assertSame(['later@example.org'], $this->addressesSent());
        $this->assertNotNull($row->fresh()->sent_at);
    }

    public function test_a_passed_date_lists_the_row_without_an_e_mail_and_the_run_goes_on(): void
    {
        $revise = $this->waiting('revise', 'late.date@example.org');
        $accept = $this->waiting('accept', 'fine@example.org');
        $this->conference->forceFill(['revisions_due_on' => '2028-11-30'])->save();

        [, $out] = $this->runJob();

        $this->assertSame("Decisions: sent 1, could not be sent 1, skipped 0.\n", $out);
        $revise = $revise->fresh();
        $this->assertNull($revise->sent_at);
        $this->assertNull($revise->send_requested_at);
        $this->assertSame(3, $revise->send_failures);
        $this->assertSame(['fine@example.org'], $this->addressesSent());
        $this->assertNotNull($accept->fresh()->sent_at);
        $this->assertSame(Submission::SUBMITTED, $revise->submission->fresh()->status);
    }

    public function test_the_output_holds_counts_only(): void
    {
        $this->waiting('accept', 'secret.person@example.org');

        [, $out] = $this->runJob();

        $this->assertMatchesRegularExpression('/\ADecisions: sent \d+, could not be sent \d+, skipped \d+\.\n\z/', $out);
        $this->assertStringNotContainsString('example.org', $out);
        $this->assertStringNotContainsString($this->conference->name, $out);
    }

    public function test_nothing_waiting_does_nothing(): void
    {
        $this->saved('accept');

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame("Decisions: sent 0, could not be sent 0, skipped 0.\n", $out);
        $this->assertSame([], $this->transport->messages);
    }

    public function test_switched_off_does_nothing_and_says_so(): void
    {
        $row = $this->waiting();
        config(['mail.default' => 'log']);

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame("Sending is switched off: the mail settings are not complete.\n", $out);
        $this->assertNull($row->fresh()->sent_at);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_no_from_address_is_switched_off_too(): void
    {
        $row = $this->waiting();
        config(['mail.from.address' => '']);

        [, $out] = $this->runJob();

        $this->assertSame("Sending is switched off: the mail settings are not complete.\n", $out);
        $this->assertNull($row->fresh()->sent_at);
    }

    public function test_a_presser_who_lost_the_role_or_the_membership_gets_nothing_sent(): void
    {
        $lost = User::factory()->withRoles(Role::FinalEditor)->create();
        $ended = User::factory()->withRoles(Role::FinalEditor)->create();
        $gone = $this->waiting('accept', 'lost@example.org', ['send_requested_by' => $lost->id]);
        $endedRow = $this->waiting('accept', 'ended@example.org', ['send_requested_by' => $ended->id]);
        DB::table('user_roles')->where('user_id', $lost->id)->delete();
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $fine = $this->waiting('accept', 'fine@example.org');

        [, $out] = $this->runJob();

        $this->assertSame("Decisions: sent 1, could not be sent 2, skipped 0.\n", $out);
        $this->assertSame(['fine@example.org'], $this->addressesSent());
        foreach ([$gone, $endedRow] as $row) {
            $row = $row->fresh();
            $this->assertNull($row->sent_at);
            $this->assertNull($row->send_requested_at);
            $this->assertSame(3, $row->send_failures);
            $this->assertSame(Submission::SUBMITTED, $row->submission->fresh()->status);
        }
        $this->assertNotNull($fine->fresh()->sent_at);
    }

    public function test_a_final_editor_presser_is_stopped_by_a_conflict_set_after_the_press_but_an_admin_is_not(): void
    {
        $row = $this->waiting('accept', 'conflict@example.org');
        DB::table('submissions')->where('id', $row->submission_id)->update(['editor_conflict' => true]);
        $byAdmin = $this->waiting('accept', 'byadmin@example.org', ['send_requested_by' => $this->admin->id]);
        DB::table('submissions')->where('id', $byAdmin->submission_id)->update(['editor_conflict' => true]);

        $this->runJob();

        $this->assertSame(['byadmin@example.org'], $this->addressesSent());
        $this->assertNull($row->fresh()->sent_at);
        $this->assertSame(3, $row->fresh()->send_failures);
        $this->assertNull($row->fresh()->send_requested_at);
    }

    public function test_a_presser_whose_submission_it_is_gets_nothing_sent(): void
    {
        $row = $this->waiting('accept', 'own@example.org');
        DB::table('submissions')->where('id', $row->submission_id)->update(['user_id' => $this->editor->id]);

        $this->runJob();

        $this->assertSame([], $this->transport->messages);
        $this->assertSame(3, $row->fresh()->send_failures);
    }

    public function test_another_kind_of_error_counts_a_failure_stops_the_run_and_lists_the_row_after_three_runs(): void
    {
        $bad = $this->waiting('accept', 'bad@example.org');
        $next = $this->waiting('accept', 'next@example.org');
        // An unknown format makes the model refuse the save of the submission: not a mail error.
        DB::table('submissions')->where('id', $bad->submission_id)->update(['format' => 'bogus']);

        [, $out] = $this->runJob();
        $this->assertStringContainsString('the run stopped.', $out);
        $this->assertSame(1, $bad->fresh()->send_failures);
        $this->assertNotNull($bad->fresh()->send_requested_at);
        $this->assertSame([], $this->transport->messages);
        $warning = collect($this->logged)->first(fn (array $line) => $line[1] === 'A decision could not be sent.');
        $this->assertSame(['decision' => $bad->id, 'error' => LogicException::class], $warning[2]);

        $this->runJob();
        $this->runJob();
        $this->assertSame(3, $bad->fresh()->send_failures);
        $this->assertNull($bad->fresh()->send_requested_at);

        $this->runJob();
        $this->assertSame(['next@example.org'], $this->addressesSent());
        $this->assertNotNull($next->fresh()->sent_at);
    }

    public function test_the_schedule_runs_every_minute_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'ern:send-decisions'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    /** R1-86: every unconfirmed decision is an e-mail whose link does not work, so a silent mail server is asked only once an hour. */
    public function test_two_unconfirmed_decisions_in_a_row_pause_the_sending(): void
    {
        $rows = array_map(fn () => $this->waiting(), range(1, 5));
        $silent = true;
        $this->transport->failure = function () use (&$silent) {
            $e = new TransportException('Connection to "mail.example.test:465" timed out.');
            $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");

            return $silent ? $e : null;
        };
        $listed = fn (): int => SubmissionDecision::where('send_failures', '>=', 3)->count();

        $this->runJob();
        $this->assertSame(1, $listed());
        $this->travel(1)->minutes();
        $this->runJob();
        $this->assertSame(2, $listed());

        $this->travel(59)->minutes();
        $this->assertSame("The mail server did not confirm the last decisions: the next try is at most an hour away.\n", $this->runJob()[1]);
        $this->assertSame(2, $listed());
        $this->actingAs($this->editor)->get('/admin/conference/ernc28/submissions')->assertOk()->assertSee('Paused: the mail server did not confirm the last e-mails.');

        $this->travel(2)->minutes();
        $this->runJob();
        $this->runJob();
        $this->assertSame(3, $listed());

        $silent = false;
        $this->travel(61)->minutes();
        $this->runJob();
        $this->assertSame(2, SubmissionDecision::whereNotNull('sent_at')->count());
        $this->assertSame(3, $listed());
        $this->assertCount(5, $rows);
        $this->actingAs($this->editor)->get('/admin/conference/ernc28/submissions')->assertOk()->assertDontSee('Paused: the mail server');
        $this->assertSame(0, SystemValue::where('key', 'like', 'decisions_%')->count());
    }

    public function test_an_unconfirmed_decision_of_long_ago_does_not_count(): void
    {
        SystemValue::put(SystemValue::DECISIONS_UNCONFIRMED_AT, now()->subDays(2)->toIso8601String());
        $this->waiting();
        $e = new TransportException('Connection to "mail.example.test:465" timed out.');
        $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");
        $this->transport->failure = fn () => $e;

        $this->runJob();

        $this->assertSame(1, SubmissionDecision::where('send_failures', '>=', 3)->count());
        $this->assertFalse(DecisionSender::isPaused());
    }

    /** R1-90: the person asks the author first, so the job must not send it a second time after the pause. */
    public function test_a_waiting_decision_sent_by_hand_without_a_confirmation_leaves_the_queue(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $e = new TransportException('Connection to "mail.example.test:465" timed out.');
        $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");
        $this->transport->failure = fn () => $e;

        $this->actingAs($this->editor)->post($this->sendUrl($row->submission), $this->seen($row->submission))
            ->assertSessionHasErrors(['decision' => DecisionSendFailed::UNCLEAR]);
        $this->assertListed($row);

        $this->transport->failure = null;
        $this->travel(2)->hours();
        $this->runJob();
        $this->assertSame([], $this->addressesSent());
    }

    public function test_a_waiting_decision_that_the_mail_server_refuses_by_hand_keeps_waiting(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $this->transport->failure = fn () => new TransportException('Connection refused');

        $this->actingAs($this->editor)->post($this->sendUrl($row->submission), $this->seen($row->submission))
            ->assertSessionHasErrors(['decision' => DecisionSendFailed::MESSAGE]);
        $this->assertNotNull($row->fresh()->send_requested_at);

        $this->transport->failure = null;
        $this->runJob();
        $this->assertSame(['a@example.org'], $this->addressesSent());
    }

    /** R1-90: the e-mail is out and the database closed the connection before the commit. */
    public function test_a_database_error_after_the_e_mail_never_sends_it_again(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $this->breakTheCommitAfterTheEmail($row);

        $this->runJob();
        $this->assertListed($row);
        $this->travel(2)->hours();
        $this->runJob();
        $this->assertSame(['a@example.org'], $this->addressesSent());
    }

    public function test_a_database_error_after_an_e_mail_by_hand_says_that_it_may_have_arrived(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $this->breakTheCommitAfterTheEmail($row);

        $this->actingAs($this->editor)->post($this->sendUrl($row->submission), $this->seen($row->submission))
            ->assertSessionHasErrors(['decision' => DecisionSendFailed::UNCLEAR]);
        $this->assertListed($row);
        $this->runJob();
        $this->assertSame(['a@example.org'], $this->addressesSent());
    }

    /** What a lost connection leaves behind: the changes of the transaction are gone, and an error. */
    private function breakTheCommitAfterTheEmail(SubmissionDecision $row): void
    {
        $broken = false;
        Events::listen(TransactionCommitted::class, function () use (&$broken, $row): void {
            if ($broken || $this->transport->messages === []) {
                return;
            }
            $broken = true;
            DB::table('submissions')->where('id', $row->submission_id)->update(['status' => Submission::SUBMITTED]);
            DB::table('submission_decisions')->where('id', $row->id)->update(['sent_at' => null, 'send_requested_at' => null, 'send_requested_by' => null, 'send_failures' => 10]);

            throw new PDOException('MySQL server has gone away');
        });
    }

    private function assertListed(SubmissionDecision $row): void
    {
        $row = $row->fresh();
        $this->assertNull($row->sent_at);
        $this->assertNull($row->send_requested_at);
        $this->assertGreaterThanOrEqual(DecisionSender::MAX_FAILURES, $row->send_failures);
    }

    /** The every-minute job waits for the same submission while the mail server hangs, and is next as soon as it is free. */
    public function test_the_job_right_after_an_unconfirmed_e_mail_by_hand_sends_nothing(): void
    {
        $this->sendUnconfirmedAndRightAfterIt(fn () => app(DecisionSender::class)->run());
    }

    public function test_send_all_pressed_during_an_unconfirmed_e_mail_does_not_send_it_again(): void
    {
        $this->sendUnconfirmedAndRightAfterIt(fn () => $this->assertSame(0, app(DecisionSender::class)->markAll($this->conference, $this->editor)));
    }

    public function test_a_second_press_during_an_unconfirmed_e_mail_does_not_send_it_again(): void
    {
        $this->sendUnconfirmedAndRightAfterIt(function (SubmissionDecision $row): void {
            try {
                app(DecisionSender::class)->send($row->submission, $this->editor, $row->id);
                $this->fail('It was sent again.');
            } catch (FinalDecisionException $busy) {
                $this->assertSame(FinalDecision::MAY_HAVE_ARRIVED, $busy->getMessage());
            }
        });
    }

    private function sendUnconfirmedAndRightAfterIt(Closure $then): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $mails = 0;
        $this->transport->failure = function () use (&$mails) {
            $mails++;
            $e = new TransportException('Connection to "mail.example.test:465" timed out.');
            $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");

            return $e;
        };
        $ran = false;
        Events::listen(TransactionRolledBack::class, function () use (&$ran, $then, $row): void {
            if (! $ran) {
                $ran = true;
                $then($row);
            }
        });

        $this->actingAs($this->editor)->post($this->sendUrl($row->submission), $this->seen($row->submission))
            ->assertSessionHasErrors(['decision' => DecisionSendFailed::UNCLEAR]);

        $this->assertTrue($ran);
        $this->travel(1)->minutes();
        $this->runJob();
        $this->assertSame(1, $mails);
        $this->assertListed($row);

        // However late, an old page and "Send all" do not send it again. The page with the warning does.
        $this->transport->failure = null;
        $this->travel(3)->days();
        $this->post($this->sendUrl($row->submission), $this->seen($row->submission))->assertSessionHasErrors(['decision' => FinalDecision::MAY_HAVE_ARRIVED]);
        $this->post($this->sendUrl($row->submission), $this->seen($row->submission) + ['knows' => $row->fresh()->send_failures + 1])->assertSessionHasErrors(['decision' => FinalDecision::MAY_HAVE_ARRIVED]);
        $this->assertSame(0, app(DecisionSender::class)->markAll($this->conference, $this->editor));
        $this->assertSame([], $this->addressesSent());
        $this->post($this->sendUrl($row->submission), $this->seen($row->submission) + ['knows' => $row->fresh()->send_failures])->assertSessionHasNoErrors();
        $this->assertSame(['a@example.org'], $this->addressesSent());
    }

    public function test_a_role_lost_between_the_two_steps_sends_nothing_and_puts_the_decision_back(): void
    {
        $row = $this->waiting('accept', 'a@example.org', ['send_failures' => 1]);
        $before = $row->fresh();
        $done = false;
        Events::listen(TransactionCommitted::class, function () use (&$done): void {
            if (! $done) {
                $done = true;
                $this->editor->roles()->delete();
            }
        });

        try {
            app(DecisionSender::class)->send($row->submission, $this->editor, $row->id);
            $this->fail('It was sent.');
        } catch (FinalDecisionException $refusal) {
            $this->assertSame(403, $refusal->abort);
        }

        $this->assertSame([], $this->addressesSent());
        $this->assertEquals($before->send_requested_at, $row->fresh()->send_requested_at);
        $this->assertSame([$before->send_requested_by, 1], [$row->fresh()->send_requested_by, $row->fresh()->send_failures]);
    }

    /** MySQL reads after the wait for the lock what was true before it, so the update has the conditions again. */
    public function test_send_all_does_not_mark_a_decision_that_went_out_after_the_list_was_read(): void
    {
        $row = $this->waiting('accept', 'a@example.org', ['send_requested_at' => null, 'send_requested_by' => null]);
        $locked = false;
        $done = false;
        DB::listen(function ($query) use (&$locked, &$done, $row): void {
            $locked = $locked || str_contains($query->sql, 'order by "id"') || str_contains($query->sql, 'order by `id`');
            if ($locked && ! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'submission_decisions')) {
                $done = true;
                DB::table('submission_decisions')->where('id', $row->id)->update(['send_failures' => 10]);
            }
        });

        $this->assertSame(0, app(DecisionSender::class)->markAll($this->conference, $this->editor));

        $this->assertTrue($done);
        $this->assertNull($row->fresh()->send_requested_at);
        $this->assertSame(10, $row->fresh()->send_failures);
    }

    public function test_change_the_decision_needs_the_warning_too_and_says_it_again(): void
    {
        $row = $this->waiting('accept', 'a@example.org', ['send_requested_at' => null, 'send_requested_by' => null, 'send_failures' => 12]);
        $url = $this->base($row->submission).'/decision';

        foreach ([[], ['knows' => 11], ['knows' => ['12']]] as $old) {
            $this->actingAs($this->editor)->delete($url, ['decision' => $row->id] + $old)->assertSessionHasErrors(['decision' => FinalDecision::MAY_HAVE_ARRIVED]);
            $this->assertNotNull($row->fresh());
        }
        $this->delete($url, ['decision' => $row->id, 'knows' => 12])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'The decision is removed. You can change it now. An e-mail with the old decision may have reached the author. Ask the author before you send a new one.');
        $this->assertNull($row->fresh());
    }

    /** What nobody knows about the first e-mail stays on the page when the next one is refused. */
    public function test_a_refused_second_try_keeps_the_warning(): void
    {
        $row = $this->waiting('accept', 'a@example.org', ['send_requested_at' => null, 'send_requested_by' => null, 'send_failures' => 10]);
        $this->transport->failure = fn () => new TransportException('Connection refused');
        $this->actingAs($this->editor)->post($this->sendUrl($row->submission), $this->seen($row->submission) + ['knows' => 10])
            ->assertSessionHasErrors(['decision' => DecisionSendFailed::MESSAGE]);
        $this->assertSame(10, $row->fresh()->send_failures);
        $this->transport->failure = null;

        $this->post($this->sendUrl($row->submission), $this->seen($row->submission) + ['knows' => 10])->assertSessionHasNoErrors();
        $this->assertSame(['a@example.org'], $this->addressesSent());
    }

    public function test_the_decision_is_out_of_the_queue_before_the_e_mail_goes_out(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $at = $row->fresh()->send_requested_at;
        $seen = [];
        $this->transport->failure = function () use (&$seen, $row) {
            $seen[] = $row->fresh()->send_requested_at;

            return null;
        };
        // What the first transaction left, before the second one starts.
        $number = null;
        Events::listen(TransactionCommitted::class, function () use (&$number, $row): void {
            $number ??= DB::table('submission_decisions')->where('id', $row->id)->whereNull('send_requested_at')->value('send_failures');
        });

        $this->runJob();

        $this->assertSame(10, (int) $number);
        $this->assertCount(1, $seen);
        $this->assertEquals($at, $row->fresh()->send_requested_at);
        $this->assertSame(0, $row->fresh()->send_failures);
        $this->assertNotNull($row->fresh()->sent_at);
    }

    public function test_a_log_that_cannot_be_written_does_not_send_it_again(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        $e = new TransportException('Connection to "mail.example.test:465" timed out.');
        $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");
        $this->transport->failure = fn () => $e;
        Log::shouldReceive('warning')->andThrow(new RuntimeException('disk full'));

        Artisan::call('ern:send-decisions');

        $this->assertListed($row);
    }

    public function test_an_error_after_one_e_mail_leaves_the_next_decision_waiting_and_it_goes_out_later(): void
    {
        $first = $this->waiting('accept', 'a@example.org');
        $next = $this->waiting('accept', 'b@example.org');
        $this->breakTheCommitAfterTheEmail($first);

        $this->runJob();
        $this->assertNotNull($next->fresh()->send_requested_at);
        $this->assertSame(0, $next->fresh()->send_failures);
        $this->runJob();

        $this->assertSame(['a@example.org', 'b@example.org'], $this->addressesSent());
        $this->assertListed($first);
    }

    /** Only the answer of the database got lost: everything is saved, so nobody reads that it is not. */
    public function test_a_saved_sending_whose_answer_got_lost_counts_as_sent(): void
    {
        $row = $this->waiting('accept', 'a@example.org');
        Events::listen(TransactionCommitted::class, function (): void {
            if ($this->transport->messages !== []) {
                throw new PDOException('MySQL server has gone away');
            }
        });

        $this->actingAs($this->editor)->post($this->sendUrl($row->submission), $this->seen($row->submission))->assertSessionHasNoErrors();

        $this->assertNotNull($row->fresh()->sent_at);
    }
}
