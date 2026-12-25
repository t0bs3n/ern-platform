<?php

namespace Tests\Feature\Console;

use App\Mail\MemberInvitation;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** R1-19: ern:invite-members. Invented members only. */
class InviteMembersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Sleep::fake();
        // The hosting sends by SMTP. Tests keep the fake or the array transport behind the same name.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
        $this->env('production');
    }

    private function env(string $env): void
    {
        $this->app['env'] = $env;
        config(['app.env' => $env]);
    }

    /** @return Collection<int, User> */
    private function imported(int $count): Collection
    {
        return User::factory()->count($count)->withoutPassword()->sequence(fn ($s) => ['email' => 'member'.$s->index.'@example.test'])
            ->create(['imported_at' => now()]);
    }

    /** @return array{int, string} */
    private function invite(array $options = []): array
    {
        $code = Artisan::call('ern:invite-members', $options);

        return [$code, Artisan::output()];
    }

    public function test_invitations_refuse_outside_the_live_site_also_as_a_trial_run(): void
    {
        $this->imported(2);
        foreach (['local', 'testing', 'staging'] as $env) {
            $this->env($env);
            foreach ([[], ['--dry-run' => true]] as $options) {
                [$code, $out] = $this->invite($options);
                $this->assertSame(1, $code, $env);
                $this->assertStringContainsString('This command runs on the live site only. Real member data never goes to staging.', $out);
            }
        }
        Mail::assertNothingSent();
        $this->assertSame(0, User::whereNotNull('invited_at')->count());
    }

    public function test_a_batch_sends_at_most_the_batch_size_in_id_order_and_marks_invited_at(): void
    {
        $members = $this->imported(5);

        [$code, $out] = $this->invite(['--batch' => 3]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Sent 3 invitations. Still waiting: 2.', $out);
        Mail::assertSent(MemberInvitation::class, 3);
        foreach ($members->take(3) as $member) {
            Mail::assertSent(MemberInvitation::class, fn (MemberInvitation $m) => $m->hasTo($member->email) && count($m->to) === 1 && ! $m->cc && ! $m->bcc);
            $this->assertNotNull($member->fresh()->invited_at);
        }
        foreach ($members->skip(3) as $member) {
            $this->assertNull($member->fresh()->invited_at);
        }
        $log = MemberAdminLog::where('action', 'invitations_sent')->sole();
        $this->assertSame('rows:3', $log->detail);
        $this->assertNull($log->actor_id);
        $this->assertNull($log->member_id);
    }

    public function test_a_second_run_continues_with_the_next_members_and_never_invites_twice(): void
    {
        $this->imported(5);

        $this->invite(['--batch' => 3]);
        [$code, $out] = $this->invite(['--batch' => 3]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Sent 2 invitations. Every imported member has an invitation now.', $out);
        Mail::assertSent(MemberInvitation::class, 5);

        [, $out] = $this->invite();
        $this->assertStringContainsString('Every imported member has an invitation now.', $out);
        Mail::assertSent(MemberInvitation::class, 5);
        $this->assertSame(2, MemberAdminLog::where('action', 'invitations_sent')->count(), 'a run that sent nothing writes no line');
    }

    public function test_a_member_who_sets_a_password_or_was_invited_during_the_run_gets_no_invitation(): void
    {
        [$first, $second, $third, $fourth] = $this->imported(4)->all();
        Sleep::whenFakingSleep(function () use ($second, $third): void {
            $second->forceFill(['password' => 'a-new-password'])->saveQuietly();
            $third->forceFill(['invited_at' => now()])->saveQuietly();
        });

        [$code, $out] = $this->invite();

        $this->assertSame(0, $code, $out);
        Mail::assertSent(MemberInvitation::class, 2);
        Mail::assertSent(MemberInvitation::class, fn (MemberInvitation $m) => $m->hasTo($first->email));
        Mail::assertSent(MemberInvitation::class, fn (MemberInvitation $m) => $m->hasTo($fourth->email));
        $this->assertStringContainsString('Sent 2 invitations. Every imported member has an invitation now.', $out);
    }

    public function test_only_one_run_sends_at_a_time(): void
    {
        $this->imported(2);
        $inner = null;
        Sleep::whenFakingSleep(function () use (&$inner): void {
            $inner ??= $this->invite();
        });

        [$code] = $this->invite();

        $this->assertSame(0, $code);
        $this->assertSame(1, $inner[0]);
        $this->assertStringContainsString('Another run is still sending invitations. Nothing was sent.', $inner[1]);
        Mail::assertSent(MemberInvitation::class, 2);
        // The lock is free again.
        $this->assertSame(0, $this->invite()[0]);
    }

    public function test_members_with_a_password_ended_or_not_imported_are_not_invited(): void
    {
        $waiting = $this->imported(1)->first();
        User::factory()->create(['email' => 'has.password@example.test', 'imported_at' => now()]);
        User::factory()->withoutPassword()->create(['email' => 'not.imported@example.test']);
        User::factory()->withoutPassword()->create(['email' => 'invited.before@example.test', 'imported_at' => now(), 'invited_at' => now()->subDay()]);
        User::factory()->withoutPassword()->unapproved()->create(['email' => 'unapproved@example.test', 'imported_at' => now()]);
        User::factory()->withoutPassword()->create(['email' => 'ended@example.test', 'imported_at' => now(), 'membership_ended_at' => now()]);

        [, $out] = $this->invite();

        $this->assertStringContainsString('Sent 1 invitations.', $out);
        Mail::assertSent(MemberInvitation::class, 1);
        Mail::assertSent(MemberInvitation::class, fn (MemberInvitation $m) => $m->hasTo($waiting->email));
    }

    public function test_a_refused_mail_stops_the_batch_and_keeps_the_rest_waiting(): void
    {
        // The real mailer with the array transport, so that the event of an e-mail going out can fail.
        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');
        $members = $this->imported(4);
        $sent = 0;
        Event::listen(MessageSending::class, function () use (&$sent) {
            if (++$sent === 3) {
                throw new \RuntimeException('Mailbox full for member1@example.test');
            }
        });
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });

        [$code, $out] = $this->invite();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Sent 2 invitations. The mail server refused the next one, so nothing more was sent. Wait, then run again. Still waiting: 2.', $out);
        $this->assertSame([true, true, false, false], $members->map(fn ($m) => $m->fresh()->invited_at !== null)->all());
        $this->assertSame('rows:2', MemberAdminLog::where('action', 'invitations_sent')->sole()->detail);
        $warning = collect($logged)->first(fn ($line) => str_contains($line, 'An invitation could not be sent.'));
        $this->assertNotNull($warning);
        $this->assertStringContainsString('"member":'.$members[2]->id, $warning);
        $this->assertStringContainsString('RuntimeException', $warning);
        $this->assertStringNotContainsString('example.test', $warning);
        $this->assertStringNotContainsString('example.test', $out);
    }

    public function test_the_pause_between_mails(): void
    {
        $this->imported(3);

        $this->invite(['--batch' => 3]);

        Sleep::assertSequence([
            Sleep::for(2000)->milliseconds(),
            Sleep::for(2000)->milliseconds(),
            Sleep::for(2000)->milliseconds(),
        ]);
    }

    public function test_a_batch_size_outside_1_to_100_is_refused(): void
    {
        $this->imported(2);

        foreach (['0', '101', '-5', 'abc', '1.5', ''] as $bad) {
            [$code, $out] = $this->invite(['--batch' => $bad]);
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('The batch size must be a whole number from 1 to 100. Nothing was sent.', $out);
        }
        Mail::assertNothingSent();

        [$code] = $this->invite(['--batch' => '100']);
        $this->assertSame(0, $code);
        Mail::assertSent(MemberInvitation::class, 2);
    }

    public function test_the_trial_run_sends_nothing(): void
    {
        $this->imported(60);

        [$code, $out] = $this->invite(['--dry-run' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Trial run: would send 50 invitations now. Waiting in all: 60.', $out);
        Mail::assertNothingSent();
        $this->assertSame(0, User::whereNotNull('invited_at')->count());
        $this->assertSame(0, MemberAdminLog::count());
        Sleep::assertNeverSlept();
    }

    public function test_the_output_holds_counts_only(): void
    {
        $this->imported(3);

        [, $out] = $this->invite();
        [, $again] = $this->invite(['--dry-run' => true]);

        foreach (User::all() as $member) {
            foreach ([$member->email, $member->first_name, $member->last_name, $member->institution] as $value) {
                $this->assertStringNotContainsString($value, $out.$again);
            }
        }
    }

    public function test_invitations_refuse_unless_the_mailer_is_smtp(): void
    {
        $this->imported(2);
        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);
            foreach ([[], ['--dry-run' => true]] as $options) {
                [$code, $out] = $this->invite($options);
                $this->assertSame(1, $code, $mailer);
                $this->assertStringContainsString('MAIL_MAILER in shared/.env is not smtp. Nothing was sent.', $out);
            }
        }
        Mail::assertNothingSent();
        $this->assertSame(0, User::whereNotNull('invited_at')->count());
    }

    public function test_one_address_the_mailer_refuses_is_skipped_and_does_not_block_the_others(): void
    {
        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');
        $members = $this->imported(3);
        $members[0]->forceFill(['email' => 'bad..address@example.test'])->save();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
            $logged[] = $log->message.' '.json_encode($log->context);
        });

        [$code, $out] = $this->invite(['--batch' => 2]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Sent 2 invitations.', $out);
        $this->assertStringContainsString('1 could not be addressed', $out);
        $this->assertNull($members[0]->fresh()->invited_at);
        $this->assertNotNull($members[1]->fresh()->invited_at);
        $this->assertNotNull($members[2]->fresh()->invited_at);
        $line = collect($logged)->first(fn ($l) => str_contains($l, 'could not be addressed'));
        $this->assertStringContainsString('"member":'.$members[0]->id, $line);
        $this->assertStringNotContainsString('example.test', $line.$out);
    }

    /** R1-83: the output is a public log, and a database error names the server, the user and the database. */
    public function test_a_database_error_prints_a_fixed_sentence_only(): void
    {
        $this->imported(1);
        foreach ([[], ['--dry-run' => true]] as $options) {
            DB::listen(fn () => throw new \RuntimeException("Access denied for user 'ern_secret'@'db.example.test'"));
            [$code, $out] = $this->invite($options);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('The invitations stopped, probably because the database did not answer.', $out);
            $this->assertStringNotContainsString('ern_secret', $out);
            $this->assertStringNotContainsString('db.example.test', $out);
        }
        Mail::assertNothingSent();
    }
}
