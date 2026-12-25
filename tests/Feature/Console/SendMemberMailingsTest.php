<?php

namespace Tests\Feature\Console;

use App\Enums\Role;
use App\Members\MailingRecipients;
use App\Members\MailingSender;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\ScriptedTransport;
use Tests\TestCase;

/** R8-06: the job that sends an e-mail to all members in batches. Invented members and addresses only. */
class SendMemberMailingsTest extends TestCase
{
    use RefreshDatabase;

    private ScriptedTransport $transport;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake(syncWithCarbon: true);
        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn () => $this->transport);
        config([
            'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'scripted'],
            'mail.from.address' => 'board@example.test', 'mail.from.name' => 'ERN',
            'ern.mailing' => ['batch' => 40, 'pause_ms' => 1000, 'max_seconds' => 50],
        ]);
        Events::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
        // No invented member is approved yet but the admin: the sender of every test mailing.
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin0@example.test']);
    }

    /** @return list<User> Approved members after the admin, ids ascending, addresses member<n>@example.test. */
    private function members(int $count, int $from = 1): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $made[] = User::factory()->create(['email' => 'member'.($from + $i).'@example.test']);
        }

        return $made;
    }

    /** @param  array<string, mixed>  $attributes */
    private function mailing(array $attributes = [], string $status = MemberMailing::WAITING): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'News from the board', 'body' => "Dear members,\n\nthe board met."])->forceFill($attributes + [
            'kind' => MemberMailing::KIND_GENERAL, 'status' => $status, 'created_by' => $this->admin->id, 'sent_by' => $this->admin->id,
            'started_at' => now(), 'recipients_count' => MailingSender::enabled() ? (new MailingRecipients)->count() : 0, 'cursor_user_id' => 0,
        ]);
        $mailing->save();

        return $mailing;
    }

    /** @return array{int, string} */
    private function runJob(): array
    {
        $code = Artisan::call('ern:send-member-mailings');

        return [$code, Artisan::output()];
    }

    /** @return list<string> */
    private function addressesSent(): array
    {
        return array_map(fn ($m) => $m['to'][0], $this->transport->messages);
    }

    private function permanent(string $address): TransportException
    {
        return $this->answer(550, '5.1.1', $address);
    }

    /** An answer of the mail server as Symfony's SMTP transport builds it: the code is the SMTP code, the text holds the rest. */
    private function answer(int $code, ?string $enhanced, string $address = 'someone'): TransportException
    {
        return new TransportException('Expected response code "250" but got code "'.$code.'", with message "'.$code.($enhanced !== null ? ' '.$enhanced : '').' '.$address.' refused".', $code);
    }

    public function test_a_run_sends_at_most_one_batch_in_id_order_and_moves_the_cursor(): void
    {
        $members = $this->members(5);
        config(['ern.mailing.batch' => 3]);
        $mailing = $this->mailing();

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame('Mailing '.$mailing->id.': sent 3, not addressable 0.'."\n", $out);
        $this->assertSame(['admin0@example.test', 'member1@example.test', 'member2@example.test'], $this->addressesSent());
        $fresh = $mailing->fresh();
        $this->assertSame($members[1]->id, $fresh->cursor_user_id);
        $this->assertSame(3, $fresh->sent_count);
        $this->assertSame(MemberMailing::SENDING, $fresh->status);
    }

    public function test_the_next_run_continues_above_the_cursor_and_finishes_with_sent_and_finished_at(): void
    {
        $this->members(6);
        config(['ern.mailing.batch' => 3]);
        $mailing = $this->mailing();

        $this->runJob();
        $this->runJob();

        $this->assertSame(['admin0@example.test', 'member1@example.test', 'member2@example.test', 'member3@example.test', 'member4@example.test', 'member5@example.test'], $this->addressesSent());
        $this->assertSame(MemberMailing::SENDING, $mailing->fresh()->status);

        $this->runJob();
        $fresh = $mailing->fresh();
        $this->assertSame(MemberMailing::SENT, $fresh->status);
        $this->assertNotNull($fresh->finished_at);
        $this->assertSame(7, $fresh->sent_count);
        $this->assertCount(7, $this->transport->messages);
        $this->assertSame('member6@example.test', $this->addressesSent()[6]);

        // Nothing is left to do: a further run sends nothing and changes nothing.
        $before = json_encode($fresh->toArray());
        $this->runJob();
        $this->assertSame($before, json_encode($mailing->fresh()->toArray()));
        $this->assertCount(7, $this->transport->messages);
    }

    public function test_a_member_approved_during_sending_above_the_cursor_gets_it_one_below_does_not(): void
    {
        $this->members(1);
        $below = User::factory()->unapproved()->create(['email' => 'below@example.test']);
        $this->members(3, 2);
        $above = User::factory()->unapproved()->create(['email' => 'above@example.test']);
        config(['ern.mailing.batch' => 3]);
        $this->mailing();
        $this->runJob(); // admin, member1, member2: the cursor is member2, above the unapproved account.

        $below->forceFill(['approved_at' => now()])->save();
        $above->forceFill(['approved_at' => now()])->save();
        $this->runJob();
        $this->runJob();

        $sent = $this->addressesSent();
        $this->assertContains('above@example.test', $sent);
        $this->assertNotContains('below@example.test', $sent);
        $this->assertSame($sent, array_values(array_unique($sent)));
    }

    public function test_an_ended_member_or_one_who_asked_to_end_never_gets_it(): void
    {
        [$ended, $asked, $kept] = $this->members(3);
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $asked->forceFill(['membership_end_requested_at' => now()])->save();
        $this->mailing();

        $this->runJob();

        $this->assertSame(['admin0@example.test', $kept->email], $this->addressesSent());
    }

    public function test_an_unapproved_account_never_gets_it(): void
    {
        $this->members(1);
        User::factory()->unapproved()->create(['email' => 'pending@example.test']);
        $this->mailing();

        $this->runJob();

        $this->assertNotContains('pending@example.test', $this->addressesSent());
        $this->assertCount(2, $this->transport->messages);
    }

    public function test_an_unusable_address_is_skipped_listed_and_counted_and_the_others_go_on(): void
    {
        [$first, $bad, $last] = $this->members(3);
        DB::table('users')->where('id', $bad->id)->update(['email' => 'not an address']);
        $mailing = $this->mailing();

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame(['admin0@example.test', $first->email, $last->email], $this->addressesSent());
        $fresh = $mailing->fresh();
        $this->assertSame(1, $fresh->failed_count);
        $this->assertSame(3, $fresh->sent_count);
        $this->assertSame(MemberMailing::SENT, $fresh->status);
        $this->assertSame([$bad->id], MemberMailingFailure::query()->where('mailing_id', $mailing->id)->pluck('user_id')->all());
        $this->assertStringContainsString('not addressable 1', $out);
        $this->assertStringNotContainsString('not an address', json_encode($this->logged));
    }

    public function test_a_transport_error_pauses_with_mail_server_and_keeps_the_cursor(): void
    {
        $members = $this->members(3);
        $this->transport->failure = fn (string $to) => $to === 'member2@example.test' ? new TransportException('Connection could not be established') : null;
        $mailing = $this->mailing();

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame(['admin0@example.test', 'member1@example.test'], $this->addressesSent());
        $fresh = $mailing->fresh();
        $this->assertSame(MemberMailing::PAUSED, $fresh->status);
        $this->assertSame('mail-server', $fresh->pause_reason);
        $this->assertNotNull($fresh->paused_at);
        $this->assertSame($members[0]->id, $fresh->cursor_user_id);
        $this->assertSame(2, $fresh->sent_count);
        $this->assertSame(0, MemberMailingFailure::count());
    }

    public function test_the_next_run_after_a_pause_continues_without_sending_anyone_twice(): void
    {
        $this->members(3);
        $failing = true;
        $this->transport->failure = function (string $to) use (&$failing) {
            return $failing && $to === 'member2@example.test' ? new TransportException('Connection could not be established') : null;
        };
        $mailing = $this->mailing();

        $this->runJob();
        $failing = false;
        $this->runJob();

        $this->assertSame(['admin0@example.test', 'member1@example.test', 'member2@example.test', 'member3@example.test'], $this->addressesSent());
        $this->assertSame(4, $mailing->fresh()->sent_count);
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
    }

    public function test_paused_at_is_kept_over_repeated_failures_and_cleared_on_success(): void
    {
        $this->members(2);
        $failing = true;
        $this->transport->failure = function (string $to) use (&$failing) {
            return $failing && $to === 'member1@example.test' ? new TransportException('Connection could not be established') : null;
        };
        $mailing = $this->mailing();

        $this->runJob();
        $since = $mailing->fresh()->paused_at;
        $this->assertNotNull($since);

        $this->travel(5)->minutes();
        $this->runJob();
        $this->assertSame(MemberMailing::PAUSED, $mailing->fresh()->status);
        $this->assertTrue($since->equalTo($mailing->fresh()->paused_at));

        $failing = false;
        $this->runJob();
        $fresh = $mailing->fresh();
        $this->assertNull($fresh->paused_at);
        $this->assertNull($fresh->pause_reason);
    }

    public function test_a_refusal_for_good_three_runs_in_a_row_lists_the_member_and_goes_on(): void
    {
        [$bad, $next] = $this->members(2);
        $this->transport->failure = fn (string $to) => $to === $bad->email ? $this->permanent($to) : null;
        $mailing = $this->mailing();

        $this->runJob();
        $this->assertSame(MemberMailing::PAUSED, $mailing->fresh()->status);
        $this->assertSame(1, $mailing->fresh()->refused_runs);
        $this->runJob();
        $this->assertSame(2, $mailing->fresh()->refused_runs);
        $this->assertSame(0, MemberMailingFailure::count());

        $this->runJob();

        $fresh = $mailing->fresh();
        $this->assertSame([$bad->id], MemberMailingFailure::pluck('user_id')->all());
        $this->assertSame(1, $fresh->failed_count);
        $this->assertSame(0, $fresh->refused_runs);
        $this->assertSame(['admin0@example.test', $next->email], $this->addressesSent());
        $this->assertSame(MemberMailing::SENT, $fresh->status);
        $this->assertNull($fresh->paused_at);
    }

    public function test_a_connection_error_or_a_temporary_refusal_between_permanent_ones_starts_the_count_again(): void
    {
        [$bad] = $this->members(1);
        $answers = [$this->permanent($bad->email), $this->permanent($bad->email), new TransportException('Expected response code "250" but got code "451", with message "451 try later".', 451), $this->permanent($bad->email)];
        $this->transport->failure = function (string $to) use (&$answers, $bad) {
            return $to === $bad->email ? array_shift($answers) : null;
        };
        $mailing = $this->mailing();

        foreach (range(1, 4) as $unused) {
            $this->runJob();
        }

        $fresh = $mailing->fresh();
        $this->assertSame(0, MemberMailingFailure::count());
        $this->assertSame(MemberMailing::PAUSED, $fresh->status);
        $this->assertSame(1, $fresh->refused_runs);
    }

    /** @return array<string, array{int, ?string, string}> what three such answers for one member lead to, and for all members */
    public static function answerClasses(): array
    {
        return [
            '550 5.1.1 bad mailbox' => [550, '5.1.1', 'address'],
            '551 5.1.6 moved' => [551, '5.1.6', 'address'],
            '553 5.1.3 bad address' => [553, '5.1.3', 'address'],
            '550 5.2.1 mailbox switched off' => [550, '5.2.1', 'address'],
            '550 5.1.0 perhaps our own sender address' => [550, '5.1.0', 'unclear'],
            '550 5.1.8 our own sender address' => [550, '5.1.8', 'unclear'],
            '550 5.7.1 policy' => [550, '5.7.1', 'unclear'],
            '550 without enhanced code' => [550, null, 'unclear'],
            '552 5.2.2 mailbox full' => [552, '5.2.2', 'unclear'],
            '554 5.7.1 rejected' => [554, '5.7.1', 'unclear'],
            '535 our sign-in' => [535, '5.7.8', 'never'],
            '571 hosting block' => [571, '5.7.1', 'never'],
            '421 temporary' => [421, '4.1.1', 'never'],
        ];
    }

    #[DataProvider('answerClasses')]
    public function test_one_refused_member_does_not_hold_up_the_others(int $code, ?string $enhanced, string $kind): void
    {
        [$bad, $next] = $this->members(2);
        $this->transport->failure = fn (string $to) => $to === $bad->email ? $this->answer($code, $enhanced, $to) : null;
        $mailing = $this->mailing();

        foreach (range(1, 3) as $unused) {
            $this->runJob();
        }

        $fresh = $mailing->fresh();
        if ($kind !== 'never') {
            $this->assertSame([$bad->id], MemberMailingFailure::pluck('user_id')->all());
            $this->assertSame(MemberMailing::SENT, $fresh->status);
            $this->assertContains($next->email, $this->addressesSent());
        } else {
            $this->assertSame(0, MemberMailingFailure::count());
            $this->assertSame(MemberMailing::PAUSED, $fresh->status);
            $this->assertSame(0, $fresh->refused_runs);
            $this->assertNull($fresh->refused_user_id);
        }
    }

    #[DataProvider('answerClasses')]
    public function test_a_block_of_our_own_e_mails_lists_one_member_at_most_and_then_waits(int $code, ?string $enhanced, string $kind): void
    {
        $members = $this->members(3);
        $this->transport->failure = fn (string $to) => $this->answer($code, $enhanced, $to);
        $mailing = $this->mailing();

        foreach (range(1, 20) as $unused) {
            $this->runJob();
        }

        // An answer that names the address is about each member. Every other answer must not leave out one after the other.
        $listed = ['address' => 4, 'unclear' => 1, 'never' => 0][$kind];
        $fresh = $mailing->fresh();
        $this->assertSame($listed, MemberMailingFailure::count());
        $this->assertSame($kind === 'address' ? MemberMailing::SENT : MemberMailing::PAUSED, $fresh->status);
        $this->assertLessThanOrEqual(MailingSender::PERMANENT_REFUSALS, $fresh->refused_runs);

        // When the block is gone, the others get the e-mail.
        $this->transport->failure = null;
        $this->runJob();
        $this->assertCount(4 - $listed, $this->addressesSent());
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertSame($kind === 'address' ? 0 : 1, (int) in_array(end($members)->email, $this->addressesSent(), true));
    }

    public function test_two_unclear_refusals_with_a_sent_e_mail_between_them_are_both_listed(): void
    {
        [$a, , $c, $last] = $this->members(4);
        $this->transport->failure = fn (string $to) => in_array($to, [$a->email, $c->email], true) ? $this->answer(550, null, $to) : null;
        $mailing = $this->mailing();

        foreach (range(1, 6) as $unused) {
            $this->runJob();
        }

        $this->assertSame([$a->id, $c->id], MemberMailingFailure::orderBy('user_id')->pluck('user_id')->all());
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertContains($last->email, $this->addressesSent());
    }

    public function test_the_refusal_count_belongs_to_the_member_and_restarts_for_another_member(): void
    {
        [$a, $b] = $this->members(2);
        // A count of two runs is left over for member $a; the member in front now is $b, so the count starts at one again.
        $mailing = $this->mailing(['cursor_user_id' => $a->id, 'refused_runs' => 2, 'refused_user_id' => $a->id]);
        $this->transport->failure = fn (string $to) => $to === $b->email ? $this->permanent($to) : null;

        $this->runJob();

        $fresh = $mailing->fresh();
        $this->assertSame(0, MemberMailingFailure::count());
        $this->assertSame(MemberMailing::PAUSED, $fresh->status);
        $this->assertSame(1, $fresh->refused_runs);
        $this->assertSame($b->id, $fresh->refused_user_id);
    }

    public function test_the_third_refusal_logs_its_own_line_and_not_the_pause_line(): void
    {
        [$bad] = $this->members(1);
        $this->transport->failure = fn (string $to) => $to === $bad->email ? $this->permanent($to) : null;
        $this->mailing();

        foreach (range(1, 3) as $unused) {
            $this->logged = [];
            $this->runJob();
        }

        $messages = array_column($this->logged, 1);
        $this->assertContains('An e-mail to all members: a member is listed as could not be sent; sending goes on.', $messages);
        $this->assertNotContains('An e-mail to all members could not be sent. Sending paused.', $messages);
    }

    public function test_two_runs_with_a_stale_mailing_send_nobody_twice(): void
    {
        $this->members(5);
        config(['ern.mailing.batch' => 1]);
        $mailing = $this->mailing();
        $stale = MemberMailing::find($mailing->id); // an object that still says "cursor 0"
        $a = new MailingSender;
        $b = new MailingSender;

        for ($i = 0; $i < 4; $i++) {
            $a->run();
            $b->run();
        }

        $addresses = $this->addressesSent();
        $this->assertSame(['admin0@example.test', 'member1@example.test', 'member2@example.test', 'member3@example.test', 'member4@example.test', 'member5@example.test'], $addresses);
        $this->assertSame(0, $stale->cursor_user_id);
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertSame(6, $mailing->fresh()->sent_count);
    }

    public function test_the_schedule_runs_every_minute_without_overlapping_for_ten_minutes(): void
    {
        $event = $this->scheduled('ern:send-member-mailings');

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    public function test_the_schedule_mutex_is_taken_once_and_a_second_start_is_skipped(): void
    {
        $this->members(2);
        $this->mailing();
        $event = $this->scheduled('ern:send-member-mailings');

        // The first check takes the lock (the first run), the second finds it held and skips the start.
        $this->assertFalse($event->shouldSkipDueToOverlapping());
        $this->assertTrue($event->shouldSkipDueToOverlapping());
    }

    private function scheduled(string $command): Event
    {
        return collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, $command));
    }

    public function test_only_the_oldest_active_mailing_is_sent_in_a_run_and_a_waiting_one_waits(): void
    {
        $this->members(1);
        $older = $this->mailing(['started_at' => now()->subHour(), 'subject' => 'Older']);
        $newer = $this->mailing(['started_at' => now(), 'subject' => 'Newer']);

        $this->runJob();

        $this->assertSame(2, $older->fresh()->sent_count);
        $this->assertSame(MemberMailing::SENT, $older->fresh()->status);
        $this->assertSame(0, $newer->fresh()->sent_count);
        $this->assertSame(MemberMailing::WAITING, $newer->fresh()->status);
        $this->assertSame(['Older', 'Older'], array_map(fn ($m) => $m['subject'], $this->transport->messages));

        $this->runJob();
        $this->assertSame(2, $newer->fresh()->sent_count);
        $this->assertSame(['Older', 'Older', 'Newer', 'Newer'], array_map(fn ($m) => $m['subject'], $this->transport->messages));
    }

    public function test_a_canceled_mailing_sends_no_more(): void
    {
        $this->members(3);
        config(['ern.mailing.batch' => 2]);
        $mailing = $this->mailing();
        $this->runJob();
        $mailing->forceFill(['status' => MemberMailing::CANCELED, 'finished_at' => now()])->save();

        $this->runJob();
        $this->runJob();

        $this->assertCount(2, $this->transport->messages);
        $this->assertSame(2, $mailing->fresh()->sent_count);
    }

    public function test_a_draft_is_never_sent(): void
    {
        $this->members(2);
        $this->mailing([], MemberMailing::DRAFT);

        [, $out] = $this->runJob();

        $this->assertCount(0, $this->transport->messages);
        $this->assertStringContainsString('No e-mail to all members is going out.', $out);
    }

    public function test_the_time_budget_ends_a_run_early(): void
    {
        // Frozen on a whole second, so real time passing between the start of the run and the first pause cannot add a second.
        $this->freezeSecond();
        $this->members(9);
        config(['ern.mailing.batch' => 60, 'ern.mailing.pause_ms' => 1000, 'ern.mailing.max_seconds' => 3]);
        $mailing = $this->mailing();

        $this->runJob();

        // Each e-mail is followed by one second; the check before the fourth e-mail finds 3 seconds gone.
        $this->assertSame(3, $mailing->fresh()->sent_count);
        $this->runJob();
        $this->assertSame(6, $mailing->fresh()->sent_count);
    }

    public function test_the_pause_between_e_mails(): void
    {
        $this->members(2);
        config(['ern.mailing.pause_ms' => 1500]);
        $this->mailing();

        $this->runJob();

        // A pause after each e-mail (three of them).
        Sleep::assertSleptTimes(3);
        Sleep::assertSlept(fn ($d) => $d->totalMilliseconds === 1500.0, 3);

        // A pause that is too short is lifted to 200 ms; a batch that is too large is cut to 60.
        Sleep::fake(syncWithCarbon: true);
        config(['ern.mailing.pause_ms' => 5, 'ern.mailing.batch' => 1000]);
        $this->members(70, 100);
        $this->mailing();
        $this->runJob();
        Sleep::assertSlept(fn ($d) => $d->totalMilliseconds === 200.0, 59);
    }

    public function test_the_record_counts_sent_failed_and_recipients(): void
    {
        [$a, $bad] = $this->members(2);
        DB::table('users')->where('id', $bad->id)->update(['email' => 'broken address']);
        $mailing = $this->mailing();

        $this->runJob();
        $this->runJob();

        $fresh = $mailing->fresh();
        $this->assertSame(3, $fresh->recipients_count);
        $this->assertSame(2, $fresh->sent_count);
        $this->assertSame(1, $fresh->failed_count);
        $this->assertSame(MemberMailing::SENT, $fresh->status);
        $this->assertSame($bad->id, $fresh->cursor_user_id);
    }

    public function test_the_mailing_sent_log_line_has_actor_and_detail_only(): void
    {
        $this->members(1);
        $mailing = $this->mailing(['subject' => 'Secret subject words']);

        $this->runJob();
        $this->runJob();

        $line = MemberAdminLog::where('action', MemberAdminLog::MAILING_SENT)->sole();
        $this->assertSame($this->admin->id, $line->actor_id);
        $this->assertNull($line->member_id);
        $this->assertSame('mailing:'.$mailing->id.' sent:2', $line->detail);
        $this->assertStringNotContainsString('Secret', json_encode($line->toArray()));
        // A further run adds no second line.
        $this->runJob();
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::MAILING_SENT)->count());
    }

    public function test_one_recipient_per_e_mail_without_name_cc_or_bcc(): void
    {
        $this->members(4);
        $this->mailing();

        $this->runJob();

        $this->assertCount(5, $this->transport->messages);
        foreach ($this->transport->messages as $message) {
            $this->assertCount(1, $message['recipients']);
            $this->assertCount(1, $message['to']);
            $this->assertSame([''], $message['to_names']);
            $this->assertSame([], $message['cc']);
            $this->assertSame([], $message['bcc']);
            $this->assertSame($message['recipients'], $message['to']);
            // No other member's address anywhere in the e-mail.
            foreach ($this->addressesSent() as $address) {
                if ($address !== $message['to'][0]) {
                    $this->assertStringNotContainsString($address, $message['text'].$message['html']);
                }
            }
        }
        $this->assertSame(array_values(array_unique($this->addressesSent())), $this->addressesSent());
        $this->assertStringContainsString('the board met.', $this->transport->messages[0]['text']);
    }

    public function test_nothing_is_queued_and_the_jobs_table_stays_empty(): void
    {
        config(['queue.default' => 'database']);
        $this->members(2);
        $this->mailing();

        $this->runJob();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(3, $this->transport->messages);
    }

    public function test_no_e_mail_address_in_any_log_line_output_or_table(): void
    {
        $members = $this->members(4);
        DB::table('users')->where('id', $members[1]->id)->update(['email' => 'broken address@example.test']);
        $this->transport->failure = fn (string $to) => $to === 'member4@example.test' ? $this->permanent($to) : null;
        $mailing = $this->mailing();
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= $this->runJob()[1];
        }

        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertNotEmpty($this->logged);
        $text = $out.json_encode($this->logged);
        foreach (['@', 'example.test', 'broken', 'refused', 'admin0', 'member1', 'member4'] as $needle) {
            $this->assertStringNotContainsString($needle, $text, $needle);
        }
        foreach (['member_mailings', 'member_mailing_failures', 'member_admin_log', 'jobs', 'cache'] as $table) {
            $dump = (string) json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString('@', $dump, $table);
            $this->assertStringNotContainsString('example.test', $dump, $table);
        }
    }

    public function test_sending_is_switched_off_unless_the_mailer_is_smtp_with_a_from_address(): void
    {
        $this->members(2);
        $mailing = $this->mailing();

        config(['mail.default' => 'log']);
        [, $out] = $this->runJob();
        $this->assertStringContainsString('Sending is switched off: the mail settings are not complete.', $out);
        $this->assertFalse(MailingSender::enabled());

        config(['mail.default' => 'smtp', 'mail.from.address' => '']);
        [, $out] = $this->runJob();
        $this->assertStringContainsString('Sending is switched off', $out);
        $this->assertFalse(MailingSender::enabled());

        $this->assertCount(0, $this->transport->messages);
        $this->assertSame(0, $mailing->fresh()->sent_count);
        $this->assertSame(MemberMailing::WAITING, $mailing->fresh()->status);

        config(['mail.from.address' => 'board@example.test']);
        $this->assertTrue(MailingSender::enabled());
    }

    public function test_an_exception_message_is_never_logged(): void
    {
        $this->members(1);
        $this->transport->failure = fn (string $to) => $to === 'member1@example.test'
            ? new RuntimeException('550 member1@example.test: mailbox unavailable', 421) : null;
        $this->mailing();

        [$code, $out] = $this->runJob();

        $this->assertSame(0, $code);
        $warnings = array_values(array_filter($this->logged, fn ($l) => $l[0] === 'warning'));
        $this->assertCount(1, $warnings);
        $this->assertSame('An e-mail to all members could not be sent. Sending paused.', $warnings[0][1]);
        $this->assertSame(['mailing', 'member', 'error', 'code'], array_keys($warnings[0][2]));
        $this->assertSame(RuntimeException::class, $warnings[0][2]['error']);
        $this->assertSame(421, $warnings[0][2]['code']);
        $this->assertStringNotContainsString('mailbox unavailable', json_encode($this->logged).$out);
        $this->assertStringNotContainsString('member1@', json_encode($this->logged).$out);
    }

    public function test_a_mailing_that_cannot_go_on_by_itself_names_the_member_and_says_what_to_do(): void
    {
        $this->admin->forceFill(['email' => 'admin0@example.test'])->save();
        [$a, $b] = $this->members(2);
        $refuse = true;
        $this->transport->failure = function (string $to) use (&$refuse, $a, $b) {
            return $refuse && in_array($to, [$a->email, $b->email], true) ? $this->answer(550, null, $to) : null;
        };
        $mailing = $this->mailing();
        $page = fn () => $this->actingAs($this->admin)->get(route('admin.members.mailings.edit', $mailing->id))->assertOk();

        foreach (range(1, 4) as $unused) {
            $this->runJob();
        }
        $page()->assertDontSee('three times, and the one before it as well');
        foreach (range(1, 3) as $unused) {
            $this->runJob();
        }
        $page()->assertSee('three times, and the one before it as well')->assertSee(e($b->full_name), false);

        // With a working address sending goes on.
        $refuse = false;
        $this->runJob();
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $page()->assertDontSee('three times, and the one before it as well');
    }

    /** R1-83: such an address was accepted once and then held up the e-mail for everybody after it. */
    public function test_an_address_that_no_mail_server_takes_is_listed_at_once_and_the_others_get_the_e_mail(): void
    {
        [$first, $second, $third] = $this->members(3);
        $first->forceFill(['email' => 'jörg@example.org'])->save();
        $second->forceFill(['email' => 'jorg@gmail'])->save();
        $mailing = $this->mailing();

        $this->runJob();

        $this->assertSame(['admin0@example.test', $third->email], $this->addressesSent());
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertSame(2, $mailing->fresh()->failed_count);
        $this->assertSame([$first->id, $second->id], MemberMailingFailure::where('reason', MemberMailingFailure::UNUSABLE)->orderBy('user_id')->pluck('user_id')->all());
        $this->assertStringNotContainsString('@', json_encode($this->logged));
    }

    private function silence(): TransportException
    {
        $e = new TransportException('Connection to "mail.example.test:465" has been closed unexpectedly.');
        $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");

        return $e;
    }

    /** R1-86: the member most likely has the e-mail, so it does not go out a second time, and the others still get theirs. */
    public function test_one_unconfirmed_e_mail_is_listed_and_the_others_go_on(): void
    {
        // The admin gets it too.
        [$a, $b, $c] = $this->members(3);
        $this->transport->failure = fn (string $to) => $to === $b->email ? $this->silence() : null;
        $mailing = $this->mailing();

        $this->runJob();
        $this->runJob();

        $this->assertNotContains($b->email, $this->addressesSent());
        $this->assertContains($a->email, $this->addressesSent());
        $this->assertContains($c->email, $this->addressesSent());
        $this->assertSame([MemberMailing::SENT, 3, 1], [$mailing->fresh()->status, $mailing->fresh()->sent_count, $mailing->fresh()->failed_count]);
    }

    /** R1-86: a server that never confirms must not make the whole e-mail "sent" with nobody confirmed. */
    public function test_a_server_that_confirms_nothing_pauses_the_e_mail_and_is_tried_once_an_hour(): void
    {
        $this->members(6);
        $silent = true;
        $this->transport->failure = function () use (&$silent) {
            return $silent ? $this->silence() : null;
        };
        $mailing = $this->mailing();

        $this->runJob();
        $this->assertSame([MemberMailing::PAUSED, MemberMailing::PAUSE_UNCONFIRMED, 2], [$mailing->fresh()->status, $mailing->fresh()->pause_reason, $mailing->fresh()->failed_count]);
        $since = $mailing->fresh()->paused_at;

        $this->travel(59)->minutes();
        $this->runJob();
        $this->assertSame(2, $mailing->fresh()->failed_count);

        $this->travel(2)->minutes();
        $this->runJob();
        $this->runJob();
        $this->assertSame(3, $mailing->fresh()->failed_count);
        $this->assertEquals($since, $mailing->fresh()->paused_at, 'The overview counts from the first pause.');

        $silent = false;
        $this->travel(61)->minutes();
        $this->runJob();
        $this->assertSame([MemberMailing::SENT, 4, 3], [$mailing->fresh()->status, $mailing->fresh()->sent_count, $mailing->fresh()->failed_count]);
    }
}
