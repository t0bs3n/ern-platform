<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Http\Controllers\Admin\AssemblyAdminController;
use App\Http\Controllers\Admin\AssemblyInvitationController;
use App\Http\Controllers\Admin\MemberMailingSendController;
use App\Mail\AssemblyInvitation;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\User;
use App\Support\SeenStamp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-08: preview, confirmation and sending of the invitation to a General Assembly. Invented members and addresses only. */
class AssemblyInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-09 12:00:00');
        config(['mail.default' => 'smtp', 'mail.from.address' => 'board@example.test']);
        $this->admin = User::factory()->withRoles(Role::Admin)->create(['email' => 'admin0@example.test']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** An assembly at a local date and time in a zone. @param  array<string, mixed>  $attributes */
    private function assembly(string $local = '2026-12-24 18:00', string $zone = 'Europe/Berlin', array $attributes = []): Assembly
    {
        $assembly = (new Assembly)->forceFill($attributes + [
            'title' => 'Invented assembly', 'format' => 'in_person', 'timezone' => $zone,
            'starts_at' => CarbonImmutable::parse($local, $zone)->utc(), 'place' => 'Invented hall, Example Street 1',
            'agenda' => "Welcome\nReports\nElections", 'status' => Assembly::DRAFT, 'created_by' => $this->admin->id,
        ]);
        $assembly->save();

        return $assembly;
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin);
    }

    private function send(Assembly $assembly): TestResponse
    {
        return $this->fresh()->post('/admin/assembly/'.$assembly->id.'/invite', ['seen' => SeenStamp::of($assembly->fresh() ?? $assembly, AssemblyInvitationController::SENT_COLUMNS)]);
    }

    private function assertError(string $message, TestResponse $response): void
    {
        $response->assertSessionHasErrors(['assembly' => $message]);
    }

    public function test_the_preview_on_a_draft_shows_html_and_plain_text_of_the_saved_values(): void
    {
        $assembly = $this->assembly('2027-03-12 18:00', attributes: ['board_message' => 'Please **come**.', 'names_statutes' => true]);

        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertOk()
            ->assertSee('Preview the invitation')
            ->assertSee('As HTML')->assertSee('As plain text')
            ->assertSee('This is the saved version. Save the assembly after a change to see it here.')
            ->assertSee('Invitation: Invented assembly on 12 March 2027')
            ->assertSee('When: 12 March 2027, 18:00 (Berlin time)')
            ->assertSee('In person at Invented hall, Example Street 1')
            ->assertSee('<li>Reports</li>', false)
            ->assertSee('2. Reports')
            ->assertSee('<strong>come</strong>', false)
            ->assertSee('Only ordinary members vote (statutes § 15). All members may attend and speak.')
            ->assertSee('The agenda includes a change of the statutes (statutes § 13 (5)).')
            ->assertSee('Send the invitation')
            ->assertSee(route('admin.assembly.invite', $assembly), false);
    }

    public function test_the_preview_button_saves_the_draft_and_jumps_to_the_preview(): void
    {
        $assembly = $this->assembly('2027-03-12 18:00');

        $this->fresh()->put('/admin/assembly/'.$assembly->id, [
            'do' => 'preview', 'title' => 'Renamed', 'date' => '2027-03-12', 'time' => '18:00', 'timezone' => 'Europe/Berlin',
            'format' => 'in_person', 'place' => 'A hall', 'agenda' => 'One',
        ])->assertRedirect(route('admin.assembly.edit', $assembly).'#preview');

        $this->assertSame('Renamed', $assembly->fresh()->title);
        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertSee('Invitation: Renamed on 12 March 2027');
    }

    public function test_the_board_words_escape_raw_html_and_drop_images_and_javascript_links(): void
    {
        $assembly = $this->assembly('2027-03-12 18:00', attributes: ['board_message' => "<script>alert(1)</script>\n\n[click](javascript:alert(1))\n\n![local picture](/img/a.png) ![outside picture](https://evil.example/a.png)"]);

        $html = (new AssemblyInvitation($assembly->invitationSubject(), $assembly->board_message, $assembly))->render();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('local picture', $html);
        $this->assertStringContainsString('outside picture', $html);

        $page = $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert', $page);
        // The plain-text version shows the typed words as text (escaped); no image and no javascript link is rendered.
        $this->assertStringNotContainsString('src="https://evil.example', $page);
        $this->assertStringNotContainsString('src="/img/a.png"', $page);
        $this->assertStringNotContainsString('href="javascript:', $page);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
    }

    public function test_the_confirmation_page_names_the_e_mail_and_post_counts(): void
    {
        User::factory()->count(2)->create();
        User::factory()->create(['invite_by_post' => true]);
        $assembly = $this->assembly();

        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/invite')->assertOk()
            ->assertSee('Send the invitation')
            ->assertSee('Invented assembly')
            ->assertSee('24 December 2026, 18:00 (Berlin time)')
            ->assertSee('Send the invitation to 3 members by e-mail now? It goes out in small batches over the next minutes and cannot be called back.')
            ->assertSee('1 member asked for invitations by post. Invite them by letter on the same day: see')
            ->assertSee('After this, date, time, format, place, video link and agenda can no longer be changed.')
            ->assertDontSee('Another e-mail to all members is going out.')
            ->assertSee('Back to the assembly');

        $general = (new MemberMailing)->fill(['subject' => 'S', 'body' => 'B'])->forceFill(['kind' => 'general', 'status' => MemberMailing::SENDING]);
        $general->save();
        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/invite')->assertSee('Another e-mail to all members is going out. The invitation goes first.');
    }

    public function test_the_confirmation_page_uses_the_singular(): void
    {
        $this->fresh()->get('/admin/assembly/'.$this->assembly()->id.'/invite')->assertSee('Send the invitation to 1 member by e-mail now?');
    }

    public function test_sending_is_refused_14_days_ahead_in_berlin(): void
    {
        $assembly = $this->assembly('2026-12-23 18:00');

        $response = $this->send($assembly)->assertRedirect(route('admin.assembly.edit', $assembly));

        $this->assertError(AssemblyInvitationController::TOO_CLOSE_MESSAGE, $response);
        $this->assertSame('14 whole days must lie between today and the assembly. Move the date, or the assembly is not properly called (statutes § 13 (4)).', AssemblyInvitationController::TOO_CLOSE_MESSAGE);
        $this->assertSame(0, MemberMailing::count());
        $this->assertSame(Assembly::DRAFT, $assembly->fresh()->status);
    }

    public function test_sending_is_accepted_15_days_ahead_in_berlin(): void
    {
        $assembly = $this->assembly('2026-12-24 08:00');

        $this->send($assembly)->assertSessionHas('status', AssemblyInvitationController::STARTED_MESSAGE)->assertSessionHasNoErrors();

        $this->assertSame(Assembly::INVITED, $assembly->fresh()->status);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function zoneDays(): array
    {
        // The clock is 2026-12-09 12:00 UTC: 10 December 01:00 in Auckland and 8 December 07:00 in New York.
        return [
            'Auckland 14 days is refused (UTC would say 15)' => ['2026-12-24 10:00', 'Pacific/Auckland', false],
            'Auckland 15 days is accepted' => ['2026-12-25 10:00', 'Pacific/Auckland', true],
            'New York 14 days is refused' => ['2026-12-22 10:00', 'America/New_York', false],
            'New York 15 days is accepted (UTC would say 14)' => ['2026-12-23 10:00', 'America/New_York', true],
        ];
    }

    #[DataProvider('zoneDays')]
    public function test_the_day_is_counted_in_the_assembly_zone_not_in_utc(string $local, string $zone, bool $accepted): void
    {
        if ($zone === 'America/New_York') {
            CarbonImmutable::setTestNow('2026-12-09 03:00:00');
        }
        $assembly = $this->assembly($local, $zone);

        $this->send($assembly);

        $this->assertSame($accepted ? Assembly::INVITED : Assembly::DRAFT, $assembly->fresh()->status);
        $this->assertSame($accepted ? 1 : 0, MemberMailing::count());
    }

    public function test_the_confirmation_page_has_no_button_when_the_assembly_is_too_close(): void
    {
        $assembly = $this->assembly('2026-12-20 18:00');

        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/invite')->assertOk()
            ->assertSee(AssemblyInvitationController::TOO_CLOSE_MESSAGE)
            ->assertDontSee(route('admin.assembly.invite.store', $assembly), false);
    }

    public function test_sending_creates_one_invitation_mailing_and_marks_the_assembly_invited(): void
    {
        User::factory()->count(2)->create();
        User::factory()->create(['invite_by_post' => true]);
        $assembly = $this->assembly(attributes: ['title' => 'The Secret Title', 'board_message' => 'Words of the board']);

        $this->send($assembly)->assertRedirect(route('admin.assembly.edit', $assembly))
            ->assertSessionHas('status', 'The invitation is going out. The e-mails go out in small batches over the next minutes.');

        $mailing = MemberMailing::sole();
        $this->assertSame('invitation', $mailing->kind);
        $this->assertSame($assembly->id, $mailing->assembly_id);
        $this->assertSame('Invitation: The Secret Title on 24 December 2026', $mailing->subject);
        $this->assertSame('Words of the board', $mailing->body);
        $this->assertSame(MemberMailing::WAITING, $mailing->status);
        $this->assertSame(3, $mailing->recipients_count);
        $this->assertSame([0, 0, 0, 0], [$mailing->sent_count, $mailing->failed_count, $mailing->by_post_count, $mailing->cursor_user_id]);
        $this->assertSame([$this->admin->id, $this->admin->id], [$mailing->created_by, $mailing->sent_by]);
        $this->assertSame('2026-12-09 12:00:00', $mailing->started_at->utc()->format('Y-m-d H:i:s'));
        $fresh = $assembly->fresh();
        $this->assertSame([Assembly::INVITED, $mailing->id], [$fresh->status, $fresh->invitation_mailing_id]);

        $line = MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_INVITED)->sole();
        $this->assertSame($this->admin->id, $line->actor_id);
        $this->assertSame('assembly:'.$assembly->id.' mailing:'.$mailing->id, $line->detail);
        $this->assertStringNotContainsString('Secret', json_encode(MemberAdminLog::all()));
    }

    public function test_a_second_send_is_refused_also_after_the_mailing_was_stopped(): void
    {
        $assembly = $this->assembly();
        $this->send($assembly);
        MemberMailing::sole()->forceFill(MemberMailing::stopValues())->save();

        $response = $this->send($assembly);

        $this->assertError(AssemblyInvitationController::SECOND_MESSAGE, $response);
        $this->assertSame('The invitation has gone out already. A second invitation is not possible.', AssemblyInvitationController::SECOND_MESSAGE);
        $this->assertSame(1, MemberMailing::count());
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_INVITED)->count());
        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/invite')->assertRedirect(route('admin.assembly.edit', $assembly));
    }

    public function test_two_sends_at_once_create_one_mailing(): void
    {
        $assembly = $this->assembly();
        // The other admin was first: the mailing exists and the assembly row does not know it yet (the unique key decides).
        (new MemberMailing)->fill(['subject' => 'Other', 'body' => ''])->forceFill(['kind' => 'invitation', 'assembly_id' => $assembly->id, 'status' => MemberMailing::WAITING])->save();

        $response = $this->send($assembly);

        $this->assertError(AssemblyInvitationController::SECOND_MESSAGE, $response);
        $this->assertSame(1, MemberMailing::count());
        $this->assertSame(Assembly::DRAFT, $assembly->fresh()->status);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_INVITED)->count());
    }

    public function test_sending_is_refused_when_the_mailer_is_not_smtp(): void
    {
        config(['mail.default' => 'log']);
        $assembly = $this->assembly();

        $this->assertError(MemberMailingSendController::OFF_MESSAGE, $this->send($assembly));
        $this->assertSame(0, MemberMailing::count());
        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/invite')->assertSee(MemberMailingSendController::OFF_MESSAGE)
            ->assertDontSee(route('admin.assembly.invite.store', $assembly), false);
    }

    public function test_sending_is_refused_without_members(): void
    {
        $this->admin->forceFill(['membership_end_requested_at' => now()])->save();
        $assembly = $this->assembly();

        $this->assertError('There are no members to send it to.', $this->send($assembly));
        $this->assertSame(0, MemberMailing::count());
        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/invite')->assertSee('There are no members to send it to.');
    }

    public function test_only_post_members_still_allows_sending(): void
    {
        $this->admin->forceFill(['invite_by_post' => true])->save();

        $this->send($this->assembly())->assertSessionHasNoErrors();

        $this->assertSame(0, MemberMailing::sole()->recipients_count);
    }

    public function test_after_sending_the_locked_fields_are_read_only_and_the_board_words_do_not_change_the_sent_text(): void
    {
        $assembly = $this->assembly(attributes: ['board_message' => 'The first words']);
        $this->send($assembly);

        $response = $this->fresh()->put('/admin/assembly/'.$assembly->id, [
            'title' => 'New title', 'board_message' => 'Other words', 'date' => '2027-05-01', 'time' => '10:00',
            'timezone' => 'Europe/Berlin', 'format' => 'in_person', 'place' => 'Elsewhere', 'agenda' => 'One',
        ]);
        $this->assertError(AssemblyAdminController::LOCKED_MESSAGE, $response);
        $this->assertSame('Invented hall, Example Street 1', $assembly->fresh()->place);
        $this->assertSame('Invented assembly', $assembly->fresh()->title);

        $this->fresh()->put('/admin/assembly/'.$assembly->id, ['title' => 'New title', 'board_message' => 'Other words'])->assertSessionHasNoErrors();

        $this->assertSame('Other words', $assembly->fresh()->board_message);
        $mailing = MemberMailing::sole();
        $this->assertSame('Invitation: Invented assembly on 24 December 2026', $mailing->subject);
        $this->assertSame('The first words', $mailing->body);

        $page = $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertOk()
            ->assertSee('The invitation as sent')
            ->assertSee('The invitation has gone out. Changes here do not change it.')
            ->assertSee('The first words')
            ->assertDontSee('Preview the invitation')
            ->assertDontSee('Send the invitation</a>', false);
        $this->assertSame(1, substr_count($page->getContent(), 'The first words</p>'));
    }

    /** @return array<string, array{string}> */
    public static function activeStatuses(): array
    {
        return ['waiting' => [MemberMailing::WAITING], 'sending' => [MemberMailing::SENDING], 'paused' => [MemberMailing::PAUSED]];
    }

    #[DataProvider('activeStatuses')]
    public function test_canceling_the_assembly_stops_an_invitation_that_is_going_out(string $status): void
    {
        $assembly = $this->assembly();
        $this->send($assembly);
        $mailing = MemberMailing::sole();
        $mailing->forceFill(['status' => $status, 'pause_reason' => $status === MemberMailing::PAUSED ? 'mail-server' : null, 'paused_at' => $status === MemberMailing::PAUSED ? now() : null, 'refused_runs' => 2, 'refused_user_id' => 5])->save();

        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/cancel')->assertOk()->assertSee('The invitation is still going out. Canceling stops it at once.');
        $this->fresh()->post('/admin/assembly/'.$assembly->id.'/cancel')->assertSessionHas('status', 'Assembly canceled. Tell the members with an e-mail to all members.');

        $fresh = $mailing->fresh();
        $this->assertSame(MemberMailing::CANCELED, $fresh->status);
        $this->assertNotNull($fresh->finished_at);
        $this->assertNull($fresh->pause_reason);
        $this->assertNull($fresh->paused_at);
        $this->assertSame(0, $fresh->refused_runs);
        $this->assertNull($fresh->refused_user_id);
        $this->assertSame(Assembly::CANCELED, $assembly->fresh()->status);
        $line = MemberAdminLog::where('action', MemberAdminLog::MAILING_CANCELED)->sole();
        $this->assertSame('mailing:'.$mailing->id, $line->detail);
    }

    public function test_canceling_the_assembly_leaves_a_finished_invitation_as_it_is(): void
    {
        $assembly = $this->assembly();
        $this->send($assembly);
        MemberMailing::sole()->forceFill(['status' => MemberMailing::SENT, 'finished_at' => now()])->save();

        $this->fresh()->get('/admin/assembly/'.$assembly->id.'/cancel')->assertOk()->assertDontSee('The invitation is still going out');
        $this->fresh()->post('/admin/assembly/'.$assembly->id.'/cancel');

        $this->assertSame(MemberMailing::SENT, MemberMailing::sole()->status);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MAILING_CANCELED)->count());
    }

    /** An invited assembly with its mailing in a state. @param  array<string, mixed>  $mailing */
    private function invited(string $local, array $mailing): Assembly
    {
        $assembly = $this->assembly($local, attributes: ['status' => Assembly::INVITED]);
        $row = (new MemberMailing)->fill(['subject' => $assembly->invitationSubject(), 'body' => ''])->forceFill($mailing + [
            'kind' => 'invitation', 'assembly_id' => $assembly->id, 'status' => MemberMailing::SENT, 'started_at' => now(),
            'recipients_count' => 10, 'sent_count' => 10,
        ]);
        $row->save();
        $assembly->forceFill(['invitation_mailing_id' => $row->id])->save();

        return $assembly;
    }

    private const LATE = 'Some invitations went out fewer than 14 days before the assembly, so it is not properly called (statutes § 13 (4)). Move the date, or cancel the assembly and invite again.';

    public function test_a_late_warning_shows_when_sending_finished_fewer_than_15_days_before(): void
    {
        $assembly = $this->invited('2026-12-23 18:00', ['finished_at' => '2026-12-09 12:00:00']);

        $this->assertTrue($assembly->invitationLate());
        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertSee(self::LATE);
    }

    public function test_a_late_warning_shows_while_sending_goes_on_past_the_deadline(): void
    {
        $assembly = $this->invited('2026-12-24 18:00', ['status' => MemberMailing::SENDING, 'sent_count' => 3]);
        $this->assertFalse($assembly->invitationLate());

        CarbonImmutable::setTestNow('2026-12-10 12:00:00');

        $this->assertTrue($assembly->fresh()->invitationLate());
        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertSee(self::LATE);
    }

    public function test_no_late_warning_when_sending_finished_in_time_even_if_the_page_is_read_later(): void
    {
        $assembly = $this->invited('2026-12-24 18:00', ['finished_at' => '2026-12-09 12:00:00']);
        CarbonImmutable::setTestNow('2026-12-20 12:00:00');

        $this->assertFalse($assembly->fresh()->invitationLate());
        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertDontSee(self::LATE)->assertDontSee('not properly called');
    }

    public function test_the_late_check_counts_in_the_assembly_zone(): void
    {
        // Finished 2026-12-09 12:00 UTC = 10 December 01:00 in Auckland; the assembly is on 25 December there: 15 days, in time.
        $assembly = $this->invited('2026-12-25 10:00', ['finished_at' => '2026-12-09 12:00:00']);
        $assembly->forceFill(['timezone' => 'Pacific/Auckland', 'starts_at' => CarbonImmutable::parse('2026-12-25 10:00', 'Pacific/Auckland')->utc()])->save();

        $this->assertFalse($assembly->fresh()->invitationLate());
    }

    public function test_a_stopped_invitation_is_explained_on_the_page(): void
    {
        $assembly = $this->invited('2026-12-24 18:00', ['status' => MemberMailing::CANCELED, 'sent_count' => 4, 'recipients_count' => 10, 'finished_at' => now()]);

        $this->assertTrue($assembly->invitationStopped());
        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertOk()
            ->assertSee('Sending the invitation was stopped after 4 of 10 members. The others were not invited by e-mail. Cancel this assembly and prepare it again, or ask the board how to invite the others.');

        $assembly->forceFill(['status' => Assembly::CANCELED])->save();
        $this->assertFalse($assembly->fresh()->invitationStopped());
    }

    public function test_the_invitation_card_shows_the_progress_in_plain_words(): void
    {
        $assembly = $this->invited('2026-12-24 18:00', ['status' => MemberMailing::SENDING, 'sent_count' => 4, 'recipients_count' => 10, 'by_post_count' => 2, 'failed_count' => 1]);

        $this->fresh()->get('/admin/assembly/'.$assembly->id)->assertOk()
            ->assertSee('Invitation')
            ->assertSee('Sent to 4 of 10 members by e-mail so far.')
            ->assertSee('Invited by letter: 2.')
            ->assertSee('Invite in writing');
    }

    public function test_the_subject_is_cut_to_fit_a_very_long_title(): void
    {
        $assembly = $this->assembly(attributes: ['title' => str_repeat('A', 150)]);

        $this->assertLessThanOrEqual(150, mb_strlen($assembly->invitationSubject()));
        $this->assertStringEndsWith(' on 24 December 2026', $assembly->invitationSubject());
        $this->send($assembly)->assertSessionHasNoErrors();
        $this->assertSame(1, MemberMailing::count());
    }

    /** R8-42: only the invitation that the page showed goes out. */
    public function test_an_assembly_that_changed_after_the_page_was_opened_is_not_sent(): void
    {
        User::factory()->create();
        $assembly = $this->assembly(attributes: ['board_message' => 'Please **come**.']);
        $url = '/admin/assembly/'.$assembly->id.'/invite';
        $page = $this->fresh()->get($url)->assertOk()->assertSee('Invented hall, Example Street 1')->assertSee('Elections')
            ->assertSee('<strong>come</strong>', false)->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));

        $assembly->fresh()->forceFill(['agenda' => "Welcome\nA new item"])->save();
        foreach ([['seen' => $m[1]], []] as $body) {
            $this->fresh()->post($url, $body)->assertRedirect($url)->assertSessionHasErrors(['assembly' => AssemblyInvitationController::CHANGED_MESSAGE]);
        }
        $this->assertSame(0, MemberMailing::count());
        $this->assertSame(Assembly::DRAFT, $assembly->fresh()->status);

        $page = $this->fresh()->get($url)->assertOk()->assertSee('A new item')->getContent();
        preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m);
        $this->fresh()->post($url, ['seen' => $m[1]])->assertSessionHasNoErrors();
        $this->assertSame(1, MemberMailing::count());
    }
}
