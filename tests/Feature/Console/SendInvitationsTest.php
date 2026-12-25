<?php

namespace Tests\Feature\Console;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\ScriptedTransport;
use Tests\TestCase;

/** R8-08: the job sends the invitation of a General Assembly. Invented members and addresses only. */
class SendInvitationsTest extends TestCase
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
        CarbonImmutable::setTestNow('2026-12-09 12:00:00');
        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn () => $this->transport);
        config([
            'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'scripted'],
            'mail.from.address' => 'board@example.test', 'mail.from.name' => 'ERN',
            'ern.mailing' => ['batch' => 40, 'pause_ms' => 1000, 'max_seconds' => 50],
            'app.url' => 'https://platform.example.test',
        ]);
        Events::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin0@example.test', 'first_name' => 'Annelie', 'last_name' => 'Adminova']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes @return list<User> */
    private function members(int $count, array $attributes = [], int $from = 1): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $made[] = User::factory()->create($attributes + ['email' => 'member'.($from + $i).'@example.test']);
        }

        return $made;
    }

    /** @param  array<string, mixed>  $attributes */
    private function assembly(array $attributes = []): Assembly
    {
        $assembly = (new Assembly)->forceFill($attributes + [
            'title' => 'Invented assembly', 'format' => 'in_person', 'timezone' => 'Europe/Berlin', 'starts_at' => '2027-03-12 17:00:00',
            'place' => 'Invented hall, Example Street 1', 'agenda' => "Welcome\nReports\nElections", 'status' => Assembly::INVITED, 'created_by' => $this->admin->id,
        ]);
        $assembly->save();

        return $assembly;
    }

    /** @param  array<string, mixed>  $attributes */
    private function invitation(Assembly $assembly, array $attributes = [], string $status = MemberMailing::WAITING): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => $assembly->invitationSubject(), 'body' => (string) $assembly->board_message])->forceFill($attributes + [
            'kind' => MemberMailing::KIND_INVITATION, 'assembly_id' => $assembly->id, 'status' => $status, 'created_by' => $this->admin->id,
            'sent_by' => $this->admin->id, 'started_at' => now(), 'recipients_count' => 0, 'cursor_user_id' => 0,
        ]);
        $mailing->save();
        $assembly->forceFill(['invitation_mailing_id' => $mailing->id])->save();

        return $mailing;
    }

    private function general(string $startedAt = '2026-12-09 11:00:00'): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'News from the board', 'body' => 'The board met.'])->forceFill([
            'kind' => MemberMailing::KIND_GENERAL, 'status' => MemberMailing::WAITING, 'created_by' => $this->admin->id, 'sent_by' => $this->admin->id,
            'started_at' => $startedAt, 'cursor_user_id' => 0,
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

    public function test_members_with_the_post_switch_get_no_e_mail_and_are_recorded_and_counted(): void
    {
        [$one, $post, $two] = [...$this->members(1), ...$this->members(1, ['invite_by_post' => true], 2), ...$this->members(1, [], 3)];
        $mailing = $this->invitation($this->assembly());

        [$code] = $this->runJob();

        $this->assertSame(0, $code);
        $this->assertSame(['admin0@example.test', $one->email, $two->email], $this->addressesSent());
        $fresh = $mailing->fresh();
        $this->assertSame(MemberMailing::SENT, $fresh->status);
        $this->assertSame([3, 1, 0], [$fresh->sent_count, $fresh->by_post_count, $fresh->failed_count]);
        $row = MemberMailingFailure::query()->where('mailing_id', $mailing->id)->sole();
        $this->assertSame([$post->id, MemberMailingFailure::BY_POST], [$row->user_id, $row->reason]);
    }

    public function test_a_member_who_switches_post_on_during_sending_above_the_cursor_gets_no_e_mail(): void
    {
        [$first, $late] = $this->members(2);
        config(['ern.mailing.batch' => 2]);
        $mailing = $this->invitation($this->assembly());

        $this->runJob();
        $this->assertSame(['admin0@example.test', $first->email], $this->addressesSent());
        $late->forceFill(['invite_by_post' => true])->save();
        $this->runJob();

        $this->assertSame(['admin0@example.test', $first->email], $this->addressesSent());
        $this->assertSame(1, $mailing->fresh()->by_post_count);
        $this->assertSame([$late->id], MemberMailingFailure::query()->where('reason', 'by_post')->pluck('user_id')->all());
    }

    public function test_a_member_who_switches_post_off_after_being_skipped_stays_on_the_letter_list(): void
    {
        [$post] = $this->members(1, ['invite_by_post' => true]);
        $mailing = $this->invitation($this->assembly());
        $this->runJob();

        $post->forceFill(['invite_by_post' => false])->save();
        $this->runJob();

        $this->assertNotContains($post->email, $this->addressesSent());
        $this->assertSame(1, MemberMailingFailure::query()->where('mailing_id', $mailing->id)->where('user_id', $post->id)->where('reason', 'by_post')->count());
    }

    public function test_each_e_mail_has_one_recipient_a_bare_address_and_no_other_member_address(): void
    {
        $this->members(4);
        $this->invitation($this->assembly());

        $this->runJob();

        $this->assertCount(5, $this->transport->messages);
        $all = ['admin0@example.test', ...array_map(fn ($n) => 'member'.$n.'@example.test', [1, 2, 3, 4])];
        foreach ($this->transport->messages as $message) {
            $this->assertCount(1, $message['recipients']);
            $this->assertCount(1, $message['to']);
            $this->assertSame([''], $message['to_names']);
            $this->assertSame([], $message['cc']);
            $this->assertSame([], $message['bcc']);
            foreach (array_diff($all, $message['to']) as $other) {
                $this->assertStringNotContainsString($other, $message['text'].$message['html']);
            }
        }
        $this->assertSame($all, $this->addressesSent());
    }

    public function test_the_e_mail_holds_date_zone_place_link_numbered_agenda_and_topic_line_in_both_versions(): void
    {
        $this->members(0);
        $cases = [
            ['in_person', "Where: In person at Invented hall, Example Street 1\n", ['Online:']],
            ['hybrid', "Where: In person at Invented hall, Example Street 1\nOnline: https://video.example.test/room?x=1&y=2\n", []],
            ['online', "Where: Online: https://video.example.test/room?x=1&y=2\n", ['In person']],
        ];
        foreach ($cases as [$format, $where, $absent]) {
            $this->transport->messages = [];
            DB::table('member_mailings')->delete();
            DB::table('assemblies')->delete();
            $assembly = $this->assembly([
                'format' => $format, 'video_link' => $format === 'in_person' ? null : 'https://video.example.test/room?x=1&y=2',
                'place' => $format === 'online' ? null : 'Invented hall, Example Street 1',
                'names_statutes' => true, 'names_dissolution' => true, 'board_message' => "Dear all,\n\n- bring a **pen**",
            ]);
            $this->invitation($assembly);

            $this->runJob();

            $mail = $this->transport->messages[0];
            $this->assertSame('Invitation: Invented assembly on 12 March 2027', $mail['subject']);
            $text = $mail['text'];
            $this->assertStringContainsString("When: 12 March 2027, 18:00 (Berlin time)\n", $text);
            $this->assertStringContainsString($where, $text);
            $this->assertStringContainsString("Agenda\n1. Welcome\n2. Reports\n3. Elections\n", $text);
            $this->assertStringContainsString('The agenda includes a change of the statutes and the dissolution of the association (statutes § 13 (5)).', $text);
            $this->assertStringContainsString("Dear all,\n\n- bring a **pen**", $text);
            $this->assertStringContainsString('Only ordinary members vote (statutes § 15). All members may attend and speak.', $text);
            $this->assertStringContainsString('To vote, sign in to the member area at https://platform.example.test/members/assemblies/'.$assembly->id.'. If you have not set a password yet, use "Forgot your password?" on the sign-in page.', $text);
            $this->assertStringContainsString('You receive this e-mail because you are a member of the Esports Research Network. Questions: board@esportsresearch.net.', $text);

            $html = $mail['html'];
            $this->assertStringContainsString('12 March 2027, 18:00 (Berlin time)', $html);
            $this->assertStringContainsString('<ol>', $html);
            $this->assertStringContainsString('<li>Reports</li>', $html);
            $this->assertStringContainsString('The agenda includes a change of the statutes and the dissolution of the association', $html);
            $this->assertStringContainsString('<strong>pen</strong>', $html);
            $this->assertStringContainsString('Invented hall, Example Street 1', $format === 'online' ? 'Invented hall, Example Street 1' : $html);
            $this->assertStringContainsString('Questions: board@esportsresearch.net.', $html);
            if ($format !== 'in_person') {
                $this->assertStringContainsString('<a href="https://video.example.test/room?x=1&amp;y=2">', $html);
            }
            foreach ($absent as $needle) {
                $this->assertStringNotContainsString($needle, $text.$html);
            }
        }
    }

    public function test_the_e_mail_holds_no_name_kind_token_or_password_link_and_has_the_footer_and_the_sign_in_line(): void
    {
        $this->members(1, ['first_name' => 'Brunhilde', 'last_name' => 'Zwickel']);
        $this->invitation($this->assembly(['board_message' => null]));

        $this->runJob();

        foreach ($this->transport->messages as $mail) {
            $all = $mail['text'].$mail['html'];
            foreach (['Annelie', 'Adminova', 'Brunhilde', 'Zwickel', 'Dear', 'Hello', 'ordinary member,', 'Extraordinary', 'token', 'reset-password', 'unsubscribe', '<img', 'candidate', 'password-reset'] as $needle) {
                $this->assertStringNotContainsString($needle, $all, $needle);
            }
            $this->assertStringContainsString('Forgot your password?', $mail['text']);
            $this->assertStringContainsString('board@esportsresearch.net', $mail['text']);
            $this->assertSame(0, substr_count($mail['text'], '?'.'token'));
        }
    }

    public function test_an_invitation_goes_before_an_e_mail_to_all_members_that_is_going_out(): void
    {
        $this->members(1);
        $general = $this->general();
        $mailing = $this->invitation($this->assembly(), ['started_at' => '2026-12-09 12:00:00']);

        $this->runJob();

        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertSame(0, $general->fresh()->sent_count);
        $this->assertSame(MemberMailing::WAITING, $general->fresh()->status);
        foreach ($this->transport->messages as $mail) {
            $this->assertStringStartsWith('Invitation: ', $mail['subject']);
        }

        $this->runJob();

        $this->assertSame(MemberMailing::SENT, $general->fresh()->status);
        $this->assertSame(2, $general->fresh()->sent_count);
    }

    public function test_the_invitation_of_a_canceled_assembly_sends_nothing_more(): void
    {
        $this->members(2);
        $assembly = $this->assembly(['status' => Assembly::CANCELED]);
        $mailing = $this->invitation($assembly);

        $this->runJob();

        $this->assertCount(0, $this->transport->messages);
        $this->assertSame(MemberMailing::CANCELED, $mailing->fresh()->status);
        $this->assertNotNull($mailing->fresh()->finished_at);
    }

    public function test_an_unusable_address_is_recorded_with_the_reason_unusable_and_finishing_writes_the_log_line(): void
    {
        [$bad] = $this->members(1);
        $this->members(1, ['invite_by_post' => true], 2);
        DB::table('users')->where('id', $bad->id)->update(['email' => 'not an address']);
        $mailing = $this->invitation($this->assembly());
        $mailing->forceFill(['sent_by' => $this->admin->id])->save();

        $this->runJob();

        $fresh = $mailing->fresh();
        $this->assertSame([MemberMailing::SENT, 1, 1, 1], [$fresh->status, $fresh->sent_count, $fresh->failed_count, $fresh->by_post_count]);
        $this->assertSame(
            ['by_post' => 1, 'unusable' => 1],
            MemberMailingFailure::query()->where('mailing_id', $mailing->id)->pluck('reason')->countBy()->sortKeys()->all(),
        );
        $line = MemberAdminLog::where('action', MemberAdminLog::INVITATION_SENT)->sole();
        $this->assertSame($this->admin->id, $line->actor_id);
        $this->assertSame('mailing:'.$mailing->id.' sent:1 post:1', $line->detail);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MAILING_SENT)->count());
        $this->assertSame('Finished sending the invitation to a General Assembly', LogLines::describe('members', $line));
        $this->assertSame('Started the invitation to a General Assembly', LogLines::describe('members', (new MemberAdminLog)->forceFill(['action' => MemberAdminLog::ASSEMBLY_INVITED])));
    }

    public function test_it_is_not_queued_and_the_jobs_table_stays_empty(): void
    {
        config(['queue.default' => 'database']);
        $this->members(2);
        $this->invitation($this->assembly());

        $this->runJob();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(3, $this->transport->messages);
    }

    public function test_no_address_or_title_in_any_log_line_or_table(): void
    {
        $this->members(2);
        $assembly = $this->assembly(['title' => 'The Very Secret Title']);
        $this->invitation($assembly);
        $this->transport->failure = fn (string $to) => $to === 'member2@example.test'
            ? new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 member2@example.test refused".', 550)
            : null;
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= $this->runJob()[1];
        }

        $text = $out.json_encode($this->logged);
        foreach (['@', 'example.test', 'Secret', 'member1', 'admin0'] as $needle) {
            $this->assertStringNotContainsString($needle, $text, $needle);
        }
        foreach (['member_admin_log', 'member_mailing_failures', 'jobs'] as $table) {
            $dump = (string) json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString('@', $dump, $table);
            $this->assertStringNotContainsString('Secret', $dump, $table);
        }
    }

    public function test_a_member_who_joined_after_the_invitation_is_not_sent_one_by_the_finished_mailing(): void
    {
        $this->members(1);
        $mailing = $this->invitation($this->assembly());
        $this->runJob();
        $this->members(1, [], 5);

        $this->runJob();

        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertNotContains('member5@example.test', $this->addressesSent());
    }

    public function test_a_run_that_handled_only_a_post_member_shows_sending_not_waiting(): void
    {
        config(['ern.mailing.batch' => 1]);
        $this->admin->forceFill(['invite_by_post' => true])->save();
        $this->members(1);
        $mailing = $this->invitation($this->assembly());

        $this->runJob();

        $fresh = $mailing->fresh();
        $this->assertCount(0, $this->transport->messages);
        $this->assertSame(1, $fresh->by_post_count);
        $this->assertSame(MemberMailing::SENDING, $fresh->status);
    }

    public function test_the_invitation_of_an_open_assembly_keeps_sending(): void
    {
        $this->members(2);
        $mailing = $this->invitation($this->assembly(['status' => Assembly::OPEN]));

        $this->runJob();

        $this->assertSame(['admin0@example.test', 'member1@example.test', 'member2@example.test'], $this->addressesSent());
        $this->assertSame(MemberMailing::SENT, $mailing->fresh()->status);
        $this->assertSame(3, $mailing->fresh()->sent_count);
    }

    /** R1-86: with a mail server that confirms nothing, an invitation waits, says why, and can be stopped by canceling the assembly. */
    public function test_an_invitation_pauses_when_the_mail_server_confirms_nothing(): void
    {
        $this->members(4);
        $this->transport->failure = function () {
            $e = new TransportException('Connection to "mail.example.test:465" timed out.');
            $e->appendDebug("> DATA\r\n< 354 go ahead\r\n> .\r\n");

            return $e;
        };
        $assembly = $this->assembly();
        $mailing = $this->invitation($assembly);

        $this->runJob();
        $this->runJob();

        $this->assertSame([MemberMailing::PAUSED, MemberMailing::PAUSE_UNCONFIRMED, 2, 0], [$mailing->fresh()->status, $mailing->fresh()->pause_reason, $mailing->fresh()->failed_count, $mailing->fresh()->sent_count]);
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk()->assertSee('Sending tries again once an hour, with the next member.');

        $assembly->forceFill(['status' => Assembly::CANCELED])->save();
        $this->transport->failure = null;
        $this->travel(61)->minutes();
        $this->runJob();
        $this->assertSame(MemberMailing::CANCELED, $mailing->fresh()->status);
        $this->assertSame([], $this->addressesSent());
    }
}
