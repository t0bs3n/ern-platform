<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Mail\MemberMailingMail;
use App\Members\AnonymizeMember;
use App\Members\MailingRecipients;
use App\Models\MemberMailing;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** R8-05: e-mails to all members, written in the Members tab: draft, preview, test. */
class MemberMailingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin.example@example.test']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function mailing(array $attributes = []): MemberMailing
    {
        $mailing = (new MemberMailing)->fill([
            'subject' => $attributes['subject'] ?? 'News from the board',
            'body' => $attributes['body'] ?? "Dear members,\n\nthe board met today.",
        ])->forceFill(array_diff_key($attributes, ['subject' => 1, 'body' => 1]) + ['kind' => MemberMailing::KIND_GENERAL, 'status' => MemberMailing::DRAFT, 'created_by' => $this->admin->id]);
        $mailing->save();

        return $mailing;
    }

    /** @param  array<string, mixed>  $extra */
    private function write(array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/admin/members/mailings', $extra + ['subject' => 'News from the board', 'body' => 'Dear members', 'do' => 'save']);
    }

    public function test_an_admin_sees_the_empty_list_and_the_write_button(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/mailings')->assertOk()
            ->assertSee('E-mails to all members')
            ->assertSee('No e-mail to all members yet.')
            ->assertSee('Write an e-mail to all members')
            ->assertSee('href="'.url('/admin/members/mailings/new').'"', false);
    }

    public function test_the_members_tab_links_to_the_mailings(): void
    {
        $this->actingAs($this->admin)->get('/admin/members')->assertOk()
            ->assertSee('href="'.url('/admin/members/mailings').'"', false)
            ->assertSee('E-mails to all members');
    }

    public function test_an_admin_saves_a_draft_and_it_appears_in_the_list(): void
    {
        $this->write(['body' => "Line one\r\nLine two"])->assertRedirect()->assertSessionHas('status', 'Draft saved.');

        $mailing = MemberMailing::sole();
        $this->assertSame('News from the board', $mailing->subject);
        $this->assertSame("Line one\nLine two", $mailing->body);
        $this->assertSame('general', $mailing->kind);
        $this->assertSame('draft', $mailing->status);
        $this->assertSame($this->admin->id, $mailing->created_by);
        $this->assertNull($mailing->sent_by);

        $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertSee('Subject')->assertSee('Message')
            ->assertSee('Plain text. Lines starting with - become a list: leave an empty line after it. Links are written as https://...', false)
            ->assertSee('Save the draft')->assertSee('Preview');
        $this->get('/admin/members/mailings')->assertOk()
            ->assertSee('News from the board')->assertSee('Draft')->assertSee('Not started')->assertSee('Not sent')
            ->assertSee($this->admin->full_name);
    }

    public function test_the_list_shows_sent_counts_and_a_member_who_has_left_as_the_sender(): void
    {
        $gone = User::factory()->create();
        $mailing = $this->mailing(['status' => 'sent', 'sent_by' => $gone->id, 'started_at' => '2026-12-10 09:05:00', 'recipients_count' => 40, 'sent_count' => 38]);
        app(AnonymizeMember::class)($gone, now());

        $this->actingAs($this->admin)->get('/admin/members/mailings')->assertOk()
            ->assertSee('Sent')->assertSee('10 December 2026, 09:05')->assertSee('sent to 38 of 40')
            ->assertSee('A member who has since left');
        $this->assertNotNull($mailing->fresh());
    }

    public function test_an_admin_changes_a_draft(): void
    {
        $mailing = $this->mailing();

        $this->actingAs($this->admin)->put('/admin/members/mailings/'.$mailing->id, ['subject' => 'Changed', 'body' => 'New text', 'do' => 'save'])
            ->assertRedirect('/admin/members/mailings/'.$mailing->id)->assertSessionHas('status', 'Draft saved.');

        $this->assertSame('Changed', $mailing->fresh()->subject);
        $this->assertSame('New text', $mailing->fresh()->body);
        $this->assertSame('draft', $mailing->fresh()->status);
    }

    public function test_preview_saves_and_shows_html_and_plain_text_side_by_side(): void
    {
        $this->write(['body' => "Hello **all**\n\n- one\n- two\n\nSee https://example.org/page", 'do' => 'preview'])
            ->assertRedirect(url('/admin/members/mailings/'.MemberMailing::sole()->id).'#preview');

        $page = $this->actingAs($this->admin)->get('/admin/members/mailings/'.MemberMailing::sole()->id)->assertOk();
        $page->assertSee('id="preview"', false)->assertSee('As HTML')->assertSee('As plain text')
            ->assertSee('<strong>all</strong>', false)->assertSee('<li>one</li>', false)
            ->assertSee('<pre class="x-pre">', false)
            ->assertSee('Hello **all**', false)
            ->assertSee('Send a test to me')
            ->assertSee('The test goes to your own address, with [Test] before the subject.')
            ->assertSee('Delete the draft');
    }

    public function test_an_admin_deletes_a_draft(): void
    {
        $mailing = $this->mailing();

        $this->actingAs($this->admin)->delete('/admin/members/mailings/'.$mailing->id)
            ->assertRedirect('/admin/members/mailings')->assertSessionHas('status', 'Draft deleted.');

        $this->assertDatabaseCount('member_mailings', 0);
    }

    public function test_subject_and_message_are_required(): void
    {
        $this->actingAs($this->admin)->post('/admin/members/mailings', ['subject' => '  ', 'body' => ''])
            ->assertSessionHasErrors(['subject' => 'Enter a subject.', 'body' => 'Write the message.']);
        $this->assertDatabaseCount('member_mailings', 0);
    }

    public function test_a_subject_over_150_characters_or_with_a_line_break_is_refused(): void
    {
        $this->write(['subject' => str_repeat('a', 150)])->assertSessionHasNoErrors();
        $this->write(['subject' => str_repeat('a', 151)])->assertSessionHasErrors(['subject' => 'The subject can have at most 150 characters.']);
        $this->write(['subject' => "Two\nlines"])->assertSessionHasErrors(['subject' => 'The subject must be on one line.']);
        $this->write(['subject' => "Header\r\nBcc: x@example.test"])->assertSessionHasErrors(['subject' => 'The subject must be on one line.']);
        $this->assertDatabaseCount('member_mailings', 1);
    }

    public function test_a_message_over_10000_characters_is_refused(): void
    {
        $this->write(['body' => str_repeat('a', 10000)])->assertSessionHasNoErrors();
        $this->write(['body' => str_repeat('a', 10001)])->assertSessionHasErrors(['body' => 'The message can have at most 10,000 characters.']);
        $this->assertDatabaseCount('member_mailings', 1);
    }

    public function test_a_forged_list_in_a_field_is_refused_not_an_error(): void
    {
        $this->write(['subject' => ['x'], 'body' => ['y']])
            ->assertSessionHasErrors(['subject' => 'Enter a subject.', 'body' => 'Write the message.']);
        $this->write(['do' => ['preview']])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('member_mailings', 1);
    }

    public function test_raw_html_in_the_message_is_not_rendered_in_the_preview_or_the_mail(): void
    {
        $mailing = $this->mailing(['body' => 'Hello <b>there</b> <script>alert(1)</script>']);

        $page = $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertOk();
        $page->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b>there</b>', false);
        $page->assertSee('&lt;script&gt;', false);

        $html = (new MemberMailingMail($mailing->subject, $mailing->body))->render();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>there</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;', $html);
    }

    public function test_a_javascript_link_in_the_message_becomes_no_link(): void
    {
        $mailing = $this->mailing(['body' => '[click](javascript:alert(1)) and [fine](https://example.org/x)']);

        $html = (new MemberMailingMail($mailing->subject, $mailing->body))->render();
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<a href="https://example.org/x">fine</a>', $html);
        $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertOk()->assertDontSee('href="javascript:', false);
    }

    public function test_the_plain_text_preview_is_escaped_on_the_page(): void
    {
        $mailing = $this->mailing(['body' => "<script>alert('x')</script> & more"]);

        $html = $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<pre class="x-pre">(.*?)<\/pre>/s', $html, $pre));
        $this->assertStringContainsString('&lt;script&gt;', $pre[1]);
        $this->assertStringNotContainsString('<script>', $pre[1]);
        $this->assertStringContainsString('&amp; more', $pre[1]);
        $this->assertStringNotContainsString('<script>alert', $html);
    }

    public function test_the_footer_is_in_both_versions(): void
    {
        $mailing = $this->mailing(['body' => "It's a message."]);
        $footer = 'You receive this e-mail because you are a member of the Esports Research Network. Questions: board@esportsresearch.net.';

        $mail = new MemberMailingMail($mailing->subject, $mailing->body);
        $mail->assertSeeInHtml($footer);
        $mail->assertSeeInText($footer);
        $this->assertStringNotContainsStringIgnoringCase('unsubscribe', $mail->render());
        $this->assertStringNotContainsStringIgnoringCase('unsubscribe', $footer);

        $page = $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertOk();
        $page->assertSee($footer);
    }

    public function test_the_plain_text_part_is_not_html_escaped(): void
    {
        $mail = new MemberMailingMail('Subject', "It's <fine> & \"quoted\".");

        $mail->assertSeeInText("It's <fine> & \"quoted\".");
        $this->assertStringNotContainsString('&#039;', $mail->render());
    }

    public function test_the_count_includes_imported_members_without_a_password_and_members_with_the_post_switch(): void
    {
        User::factory()->count(2)->create();
        User::factory()->withoutPassword()->create(['imported_at' => now()]);
        User::factory()->byPost()->create();

        // The four members and the admin.
        $this->assertSame(5, app(MailingRecipients::class)->count());
        $this->actingAs($this->admin)->get('/admin/members/mailings/new')->assertOk()
            ->assertSee("This goes to 5 approved members, one e-mail each. Nobody sees another member's address.", false);
    }

    public function test_the_count_leaves_out_ended_unapproved_and_left_members(): void
    {
        User::factory()->create();
        User::factory()->unapproved()->create();
        User::factory()->create(['membership_end_requested_at' => now()]);
        $ended = User::factory()->create();
        app(AnonymizeMember::class)($ended, now());
        User::factory()->create(['membership_ended_at' => now()]);

        // The member and the admin.
        $this->assertSame(2, app(MailingRecipients::class)->count());
    }

    public function test_the_count_says_one_approved_member_in_the_singular(): void
    {
        $this->actingAs($this->admin)->get('/admin/members/mailings/new')->assertOk()
            ->assertSee("This goes to 1 approved member, one e-mail each. Nobody sees another member's address.", false);
    }

    public function test_the_test_goes_only_to_the_admins_own_address_once_with_test_in_the_subject(): void
    {
        Mail::fake();
        User::factory()->count(3)->create();
        $mailing = $this->mailing(['subject' => 'News from the board']);

        $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test')
            ->assertRedirect('/admin/members/mailings/'.$mailing->id)->assertSessionHas('status', 'Test sent to your own address.');

        Mail::assertSent(MemberMailingMail::class, 1);
        Mail::assertNothingQueued();
        Mail::assertSent(MemberMailingMail::class, function (MemberMailingMail $mail) {
            return $mail->hasTo('admin.example@example.test')
                && count($mail->to) === 1 && ($mail->to[0]['name'] ?? null) === null
                && $mail->cc === [] && $mail->bcc === [] && $mail->replyTo === []
                && $mail->envelope()->subject === '[Test] News from the board';
        });
    }

    public function test_an_address_in_the_test_post_is_ignored(): void
    {
        Mail::fake();
        $mailing = $this->mailing();

        $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test', ['email' => 'someone.else@example.test', 'to' => 'x@example.test', 'cc' => 'y@example.test'])->assertRedirect();

        Mail::assertSent(MemberMailingMail::class, 1);
        Mail::assertSent(MemberMailingMail::class, fn ($mail) => $mail->hasTo('admin.example@example.test') && ! $mail->hasTo('someone.else@example.test') && ! $mail->hasCc('y@example.test'));
    }

    public function test_the_sixth_test_in_an_hour_is_refused_with_the_message(): void
    {
        Mail::fake();
        $mailing = $this->mailing();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test')->assertSessionHas('status', 'Test sent to your own address.');
        }
        $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test')
            ->assertRedirect()->assertSessionHas('status', 'You sent five tests in the last hour. Please try again later.');

        Mail::assertSent(MemberMailingMail::class, 5);
    }

    public function test_the_limit_key_holds_no_readable_id(): void
    {
        $request = Request::create('/admin/members/mailings/1/test', 'POST');
        $request->setUserResolver(fn () => $this->admin);

        $limit = RateLimiter::limiter('mailing-test')($request);

        $this->assertMatchesRegularExpression('/^mailing-test\|[0-9a-f]{64}$/', $limit->key);
        // The key is a hash, never the plain member id (a hash may start with the same digit by chance).
        $this->assertNotSame('mailing-test|'.$this->admin->id, $limit->key);
    }

    public function test_a_failed_test_is_logged_with_the_error_class_only(): void
    {
        $mailing = $this->mailing();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Cannot reach admin.example@example.test'));
        Log::spy();

        $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test')
            ->assertRedirect()->assertSessionHasErrors(['mailing' => 'The test could not be sent. Check the mail settings on the System page.']);

        Log::shouldHaveReceived('warning')->once()->with('A test of an e-mail to all members could not be sent.', ['mailing' => $mailing->id, 'error' => \RuntimeException::class]);
    }

    public function test_a_mailing_that_started_sending_is_read_only(): void
    {
        $mailing = $this->mailing(['status' => 'sending']);
        $sentence = 'Sending has started. This e-mail can no longer be changed.';

        $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertOk()
            ->assertSee($sentence)->assertSee('News from the board')->assertSee('As HTML')
            ->assertDontSee('Save the draft')->assertDontSee('Delete the draft')->assertDontSee('name="body"', false);

        $this->put('/admin/members/mailings/'.$mailing->id, ['subject' => 'Changed', 'body' => 'Changed'])
            ->assertRedirect('/admin/members/mailings/'.$mailing->id)->assertSessionHasErrors(['mailing' => $sentence]);
        $this->delete('/admin/members/mailings/'.$mailing->id)
            ->assertRedirect('/admin/members/mailings/'.$mailing->id)->assertSessionHasErrors(['mailing' => $sentence]);

        $this->assertSame('News from the board', $mailing->fresh()->subject);
        $this->assertDatabaseHas('member_mailings', ['id' => $mailing->id]);
    }

    public function test_an_invitation_mailing_cannot_be_changed_deleted_or_tested_here(): void
    {
        Mail::fake();
        $mailing = $this->mailing(['kind' => 'invitation']);

        $this->actingAs($this->admin)->get('/admin/members/mailings/'.$mailing->id)->assertNotFound();
        $this->put('/admin/members/mailings/'.$mailing->id, ['subject' => 'Changed', 'body' => 'Changed'])->assertNotFound();
        $this->delete('/admin/members/mailings/'.$mailing->id)->assertNotFound();
        $this->post('/admin/members/mailings/'.$mailing->id.'/test')->assertNotFound();

        $this->assertSame('News from the board', $mailing->fresh()->subject);
        Mail::assertNothingSent();
        $this->get('/admin/members/mailings')->assertDontSee('News from the board');
    }

    public function test_a_mailing_that_started_sending_cannot_be_tested(): void
    {
        Mail::fake();
        $mailing = $this->mailing(['status' => 'sending']);

        $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test')->assertNotFound();

        Mail::assertNothingSent();
    }

    public function test_a_wrong_role_gets_403_on_every_test_post_and_is_never_throttled(): void
    {
        Mail::fake();
        $mailing = $this->mailing();
        $editor = User::factory()->withRoles(Role::Editor)->create();

        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($editor)->post('/admin/members/mailings/'.$mailing->id.'/test')->assertForbidden();
        }

        Mail::assertNothingSent();
    }

    public function test_an_unknown_mailing_answers_404(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/members/mailings/999')->assertNotFound();
        $this->put('/admin/members/mailings/999', ['subject' => 'a', 'body' => 'b'])->assertNotFound();
        $this->delete('/admin/members/mailings/999')->assertNotFound();
        $this->post('/admin/members/mailings/999/test')->assertNotFound();
    }

    public function test_nothing_is_written_to_the_jobs_table(): void
    {
        // The array mailer really sends (no fake), so a queued mail would show up in the jobs table.
        config(['mail.default' => 'array', 'queue.default' => 'database']);
        $mailing = $this->mailing();

        $this->actingAs($this->admin)->post('/admin/members/mailings/'.$mailing->id.'/test')->assertSessionHas('status', 'Test sent to your own address.');
        $this->write()->assertRedirect();

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_the_mail_is_never_queued_and_holds_no_model(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new MemberMailingMail('a', 'b'));
        $this->assertNotContains(SerializesModels::class, class_uses(MemberMailingMail::class));
    }
}
