<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Http\Controllers\Admin\MemberMailingSendController;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R8-06: the confirmation page, "Send to all members", the progress and "Stop sending". Invented members only. */
class MemberMailingSendTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array'], 'mail.from.address' => 'board@example.test']);
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin0@example.test']);
        User::factory()->count(2)->create();
    }

    /** @param  array<string, mixed>  $attributes */
    private function mailing(array $attributes = [], string $status = MemberMailing::DRAFT): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'News from the board', 'body' => 'Dear members'])
            ->forceFill($attributes + ['kind' => MemberMailing::KIND_GENERAL, 'status' => $status, 'created_by' => $this->admin->id]);
        $mailing->save();

        return $mailing;
    }

    private function asAdmin()
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin);
    }

    /** @return array{seen: string} What the confirmation page carries. */
    private function seen(MemberMailing $mailing): array
    {
        return ['seen' => SeenStamp::of($mailing->fresh(), MemberMailingSendController::SENT_COLUMNS)];
    }

    /** R8-42: only the text that the page showed goes out. */
    public function test_a_text_that_changed_after_the_page_was_opened_is_not_sent(): void
    {
        $mailing = $this->mailing();
        $page = $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id.'/send')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $address = '/admin/members/mailings/'.$mailing->id.'/send';

        $mailing->fresh()->update(['body' => 'Half a sentence that another admin']);
        foreach ([['seen' => $m[1]], [], ['seen' => ['x']]] as $body) {
            $this->asAdmin()->post($address, $body)->assertRedirect($address)
                ->assertSessionHasErrors(['mailing' => 'The text changed after you opened this page. Nothing was sent. Read it again, then send it.']);
            $this->assertSame(MemberMailing::DRAFT, $mailing->fresh()->status);
        }

        // The page opened again shows the new text, and that one can be sent.
        $page = $this->asAdmin()->get($address)->assertOk()->assertSee('Half a sentence that another admin')->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m);
        $this->asAdmin()->post($address, ['seen' => $m[1]])->assertSessionHasNoErrors();
        $this->assertSame(MemberMailing::WAITING, $mailing->fresh()->status);
    }

    public function test_the_confirmation_page_shows_the_count_and_the_wording(): void
    {
        $mailing = $this->mailing();

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id.'/send')->assertOk()
            ->assertSee('News from the board')
            ->assertSee('Send this e-mail to 3 members now? It goes out in small batches over the next minutes and cannot be called back.')
            ->assertSee('Send to all members')->assertSee('Back to the e-mail');

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertSee('/admin/members/mailings/'.$mailing->id.'/send', false);
    }

    public function test_send_sets_waiting_started_at_recipients_count_and_sent_by(): void
    {
        $mailing = $this->mailing();
        $this->travelTo('2026-12-10 09:05:00');

        $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/send', $this->seen($mailing))
            ->assertRedirect('/admin/members/mailings/'.$mailing->id)
            ->assertSessionHas('status', 'Sending has started. The e-mails go out in small batches over the next minutes.');

        $fresh = $mailing->fresh();
        $this->assertSame(MemberMailing::WAITING, $fresh->status);
        $this->assertSame($this->admin->id, $fresh->sent_by);
        $this->assertSame('2026-12-10 09:05:00', $fresh->started_at->format('Y-m-d H:i:s'));
        $this->assertSame(3, $fresh->recipients_count);
        $this->assertSame(0, $fresh->cursor_user_id);
        $this->assertSame(0, $fresh->sent_count);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertSee('Waiting to start. Sending begins within a few minutes.')->assertSee('Stop sending');
    }

    public function test_send_is_refused_for_a_mailing_that_is_not_a_draft(): void
    {
        foreach ([MemberMailing::WAITING, MemberMailing::SENDING, MemberMailing::PAUSED, MemberMailing::SENT, MemberMailing::CANCELED] as $status) {
            $mailing = $this->mailing(['sent_count' => 1, 'recipients_count' => 3, 'started_at' => '2026-12-01 10:00:00'], $status);
            $before = json_encode($mailing->fresh()->toArray());

            $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/send', $this->seen($mailing))
                ->assertRedirect('/admin/members/mailings/'.$mailing->id)
                ->assertSessionHasErrors(['mailing' => 'Sending has started. This e-mail can no longer be changed.']);
            $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id.'/send')
                ->assertRedirect('/admin/members/mailings/'.$mailing->id);

            $this->assertSame($before, json_encode($mailing->fresh()->toArray()), $status);
        }

        // A double click: the second post finds a waiting mailing and changes nothing.
        $draft = $this->mailing();
        $this->asAdmin()->post('/admin/members/mailings/'.$draft->id.'/send', $this->seen($draft))->assertSessionHasNoErrors();
        $started = $draft->fresh()->started_at;
        $this->travel(1)->minutes();
        $this->asAdmin()->post('/admin/members/mailings/'.$draft->id.'/send', $this->seen($draft))->assertSessionHasErrors('mailing');
        $this->assertTrue($started->equalTo($draft->fresh()->started_at));
    }

    public function test_send_is_refused_when_sending_is_switched_off(): void
    {
        $mailing = $this->mailing();
        config(['mail.default' => 'log']);

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id.'/send')->assertOk()
            ->assertSee('Sending is switched off: the mail settings are not complete.')
            ->assertDontSee('Send this e-mail to')->assertDontSee('<button', false);
        $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/send', $this->seen($mailing))
            ->assertSessionHasErrors(['mailing' => 'Sending is switched off: the mail settings are not complete.']);

        $this->assertSame(MemberMailing::DRAFT, $mailing->fresh()->status);

        config(['mail.default' => 'smtp', 'mail.from.address' => '']);
        $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/send', $this->seen($mailing))->assertSessionHasErrors('mailing');
        $this->assertSame(MemberMailing::DRAFT, $mailing->fresh()->status);
    }

    public function test_send_is_refused_with_no_recipients(): void
    {
        $mailing = $this->mailing();
        User::query()->update(['approved_at' => null]);

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id.'/send')->assertOk()
            ->assertSee('There are no members to send it to.')->assertDontSee('Send this e-mail to');
        $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/send', $this->seen($mailing))
            ->assertSessionHasErrors(['mailing' => 'There are no members to send it to.']);

        $this->assertSame(MemberMailing::DRAFT, $mailing->fresh()->status);
    }

    public function test_the_draft_is_read_only_after_send(): void
    {
        $mailing = $this->mailing();
        $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/send', $this->seen($mailing));
        $before = json_encode($mailing->fresh()->toArray());

        $this->asAdmin()->put('/admin/members/mailings/'.$mailing->id, ['subject' => 'Changed', 'body' => 'Changed', 'do' => 'save'])
            ->assertSessionHasErrors('mailing');
        $this->asAdmin()->delete('/admin/members/mailings/'.$mailing->id)->assertSessionHasErrors('mailing');
        $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/test')->assertNotFound();

        $this->assertSame($before, json_encode($mailing->fresh()->toArray()));
        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertDontSee('Save the draft')->assertDontSee('Delete the draft')->assertDontSee('Send a test to me');
    }

    public function test_stop_sending_sets_canceled_and_finished_at_and_keeps_counts(): void
    {
        foreach ([MemberMailing::WAITING, MemberMailing::SENDING, MemberMailing::PAUSED] as $status) {
            $mailing = $this->mailing(['sent_count' => 2, 'recipients_count' => 3, 'cursor_user_id' => 5, 'started_at' => now()->subHour(), 'pause_reason' => $status === MemberMailing::PAUSED ? 'mail-server' : null, 'paused_at' => $status === MemberMailing::PAUSED ? now() : null], $status);

            $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/cancel')
                ->assertRedirect('/admin/members/mailings/'.$mailing->id)
                ->assertSessionHas('status', 'Sending stopped. E-mails that went out stay counted.');

            $fresh = $mailing->fresh();
            $this->assertSame(MemberMailing::CANCELED, $fresh->status);
            $this->assertNotNull($fresh->finished_at);
            $this->assertSame(2, $fresh->sent_count);
            $this->assertSame(3, $fresh->recipients_count);
            $this->assertSame(5, $fresh->cursor_user_id);
            $this->assertNull($fresh->pause_reason);

            $line = MemberAdminLog::where('action', MemberAdminLog::MAILING_CANCELED)->where('detail', 'mailing:'.$mailing->id)->sole();
            $this->assertSame($this->admin->id, $line->actor_id);
            $this->assertNull($line->member_id);
            $this->assertSame('Stopped sending an e-mail to all members', LogLines::describe('members', $line));
        }
        $this->assertSame(3, MemberAdminLog::where('action', MemberAdminLog::MAILING_CANCELED)->count());
        $this->assertSame('Sent an e-mail to all members', LogLines::describe('members', (new MemberAdminLog)->forceFill(['action' => MemberAdminLog::MAILING_SENT])));
    }

    public function test_stop_is_refused_for_a_draft_sent_or_canceled_mailing(): void
    {
        foreach ([MemberMailing::DRAFT, MemberMailing::SENT, MemberMailing::CANCELED] as $status) {
            $mailing = $this->mailing(['sent_count' => 1], $status);
            $before = json_encode($mailing->fresh()->toArray());

            $this->asAdmin()->post('/admin/members/mailings/'.$mailing->id.'/cancel')
                ->assertSessionHasErrors(['mailing' => 'Only an e-mail that is being sent can be stopped.']);

            $this->assertSame($before, json_encode($mailing->fresh()->toArray()), $status);
        }
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MAILING_CANCELED)->count());
    }

    public function test_the_page_shows_progress_for_each_status_and_names_never_addresses(): void
    {
        $started = ['started_at' => '2026-12-10 09:05:00', 'recipients_count' => 40, 'sent_count' => 12];

        $sending = $this->mailing($started, MemberMailing::SENDING);
        $this->asAdmin()->get('/admin/members/mailings/'.$sending->id)->assertOk()
            ->assertSee('Started 10 December 2026, 09:05 UTC. Sent to 12 of 40 members so far.')->assertSee('Stop sending');

        $paused = $this->mailing($started + ['paused_at' => '2026-12-10 09:20:00', 'pause_reason' => 'mail-server'], MemberMailing::PAUSED);
        $this->asAdmin()->get('/admin/members/mailings/'.$paused->id)->assertOk()
            ->assertSee('Paused since 10 December 2026, 09:20 UTC: the mail server refused an e-mail. Sending tries again every minute.')
            ->assertSee('Sent to 12 of 40 members so far.');
        $paused->forceFill(['pause_reason' => MemberMailing::PAUSE_UNCONFIRMED])->save();
        $this->asAdmin()->get('/admin/members/mailings/'.$paused->id)->assertOk()->assertDontSee('every minute')
            ->assertSee('the mail server did not confirm the last e-mails. Sending tries again once an hour, with the next member.');

        $sent = $this->mailing(array_merge($started, ['finished_at' => '2026-12-10 09:40:00', 'sent_count' => 40]), MemberMailing::SENT);
        $this->asAdmin()->get('/admin/members/mailings/'.$sent->id)->assertOk()
            ->assertSee('Started 10 December 2026, 09:05 UTC, finished 10 December 2026, 09:40 UTC. Sent to 40 of 40 members.')
            ->assertDontSee('Could not be sent')->assertDontSee('Stop sending');

        $zed = User::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Zander', 'email' => 'zoe.zander@example.test']);
        $abe = User::factory()->create(['first_name' => 'Abe', 'last_name' => 'Adler', 'email' => 'abe.adler@example.test']);
        $canceled = $this->mailing($started + ['finished_at' => '2026-12-10 09:15:00', 'failed_count' => 2], MemberMailing::CANCELED);
        foreach ([$zed, $abe] as $member) {
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $canceled->id, 'user_id' => $member->id]);
        }
        $page = $this->asAdmin()->get('/admin/members/mailings/'.$canceled->id)->assertOk()
            ->assertSee('Started 10 December 2026, 09:05 UTC, stopped 10 December 2026, 09:15 UTC. Sent to 12 of 40 members.')
            ->assertSee('Could not be sent, or was not confirmed by the mail server (2): Abe Adler, Zoe Zander.')
            ->assertDontSee('zoe.zander@example.test')->assertDontSee('abe.adler@example.test')->assertDontSee('example.test');
        $page->assertDontSee('Stop sending');

        $this->asAdmin()->get('/admin/members/mailings')->assertOk()->assertSee('10 December 2026, 09:05 UTC');
    }

    public function test_the_page_says_so_when_sending_is_switched_off_for_a_mailing_that_is_going_out(): void
    {
        $mailing = $this->mailing(['started_at' => now(), 'recipients_count' => 3], MemberMailing::WAITING);
        config(['mail.default' => 'log']);

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertSee('Sending is switched off: the mail settings are not complete.');
    }

    public function test_a_name_with_html_is_escaped_in_the_failure_list(): void
    {
        $member = User::factory()->create(['first_name' => '<script>alert(1)</script>', 'last_name' => 'Evil']);
        $mailing = $this->mailing(['started_at' => now(), 'recipients_count' => 3, 'finished_at' => now(), 'failed_count' => 1], MemberMailing::SENT);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id]);

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Evil', false);
    }

    public function test_without_a_fresh_password_check_the_password_is_asked_first(): void
    {
        $draft = $this->mailing();
        $sending = $this->mailing(['started_at' => now(), 'recipients_count' => 3], MemberMailing::SENDING);
        $old = $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin);

        $old->get('/admin/members/mailings/'.$draft->id.'/send')->assertRedirect('/members/confirm-password');
        $old->post('/admin/members/mailings/'.$draft->id.'/send', $this->seen($draft))->assertRedirect('/members/confirm-password');
        $old->post('/admin/members/mailings/'.$sending->id.'/cancel')->assertRedirect('/members/confirm-password');

        $this->assertSame(MemberMailing::DRAFT, $draft->fresh()->status);
        $this->assertSame(MemberMailing::SENDING, $sending->fresh()->status);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MAILING_CANCELED)->count());

        $fresh = $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->unix()])->actingAs($this->admin);
        $fresh->post('/admin/members/mailings/'.$sending->id.'/cancel')->assertSessionHasNoErrors();
        $this->assertSame(MemberMailing::CANCELED, $sending->fresh()->status);
    }

    public function test_the_page_of_an_e_mail_lists_only_the_unusable_failures(): void
    {
        $ok = User::factory()->create(['first_name' => 'Ulla', 'last_name' => 'Unusable']);
        $post = User::factory()->create(['first_name' => 'Pia', 'last_name' => 'Postal']);
        $mailing = $this->mailing(['started_at' => '2026-12-10 09:05:00', 'finished_at' => '2026-12-10 09:15:00', 'recipients_count' => 5, 'sent_count' => 3, 'failed_count' => 1], MemberMailing::SENT);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $ok->id, 'reason' => 'unusable']);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $post->id, 'reason' => 'by_post']);

        $this->asAdmin()->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertSee('Could not be sent, or was not confirmed by the mail server (1): Ulla Unusable.')
            ->assertDontSee('Pia Postal');
    }
}
