<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\MyLecturesLink;
use App\Mail\ProposalAddressChanged;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalContact;
use App\Teaching\ProposalWorkflow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-18: "Change name or e-mail address". All people are invented. */
class ProposalContactChangeTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
        Mail::fake();
    }

    /** @param  array<string, mixed>  $values */
    private function change(LectureProposal $proposal, array $values, ?string $hash = null)
    {
        $proposal = $proposal->fresh();
        $body = $values + ['name' => $proposal->name, 'email' => $proposal->email, 'contact_hash' => $hash ?? ProposalContact::contactHash($proposal->name, $proposal->email)];

        return $this->actingAs($this->team)->put('/admin/teaching/proposals/'.$proposal->id.'/contact', $body);
    }

    public function test_a_new_address_gets_a_new_link_and_the_old_link_gives_404(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['email' => 'old@example.test']);

        $this->change($proposal, ['email' => 'new@example.test'])->assertSessionHas('status', 'Saved. The new address got a new private link, and the old address got a notice.');

        $this->assertSame('new@example.test', $proposal->fresh()->email);
        $this->get('/teaching/my-lectures/'.$old)->assertNotFound();
        $url = Mail::sent(MyLecturesLink::class)->first()->links[0]['url'];
        $this->get('/teaching/my-lectures/'.substr($url, -48))->assertOk();
    }

    public function test_the_new_address_gets_the_link_email(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test']);

        $this->change($proposal, ['email' => ' New@Example.test '])->assertSessionHasNoErrors();

        Mail::assertSent(MyLecturesLink::class, 1);
        Mail::assertSent(MyLecturesLink::class, fn (MyLecturesLink $m) => $m->hasTo('new@example.test') && count($m->to) === 1 && $m->to[0]['name'] === null && $m->reason === 'address');
        Mail::assertNotQueued(MyLecturesLink::class);
        $mail = Mail::sent(MyLecturesLink::class)->first();
        $team = (string) config('ern.lecture_team_email');
        foreach ([$mail->render(), view('mail.my-lectures-link-text', ['links' => $mail->links, 'team' => $team, 'reason' => 'address'])->render()] as $text) {
            $this->assertStringContainsString('The ERN lecture team changed the e-mail address of your lecture proposal to this address, on request.', $text);
            $this->assertStringContainsString('If you did not expect this e-mail, write to the lecture team at '.$team.'.', $text);
        }
    }

    public function test_the_old_address_gets_the_notice_without_the_new_address_name_title_or_link(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test', 'name' => 'Zora Invented', 'title' => 'A secret invented title']);

        $this->change($proposal, ['email' => 'new@example.test', 'name' => 'Nina Newname']);

        Mail::assertSent(ProposalAddressChanged::class, 1);
        Mail::assertSent(ProposalAddressChanged::class, fn ($m) => $m->hasTo('old@example.test') && count($m->to) === 1 && $m->to[0]['name'] === null
            && $m->envelope()->subject === 'The e-mail address of your lecture proposal was changed');
        Mail::assertNotQueued(ProposalAddressChanged::class);
        $mail = Mail::sent(ProposalAddressChanged::class)->first();
        $team = (string) config('ern.lecture_team_email');
        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
        foreach ([$mail->render(), view('mail.proposal-address-changed-text', ['team' => $team])->render()] as $text) {
            $this->assertStringContainsString('The e-mail address of your lecture proposal was changed by the ERN lecture team. If you did not ask for this, write to '.$team.'.', $text);
            foreach (['new@example.test', 'Zora', 'Nina', 'secret invented title', 'my-lectures'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text);
            }
        }
    }

    public function test_a_changed_name_alone_renews_nothing_and_sends_nothing(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['name' => 'Zora Invented']);
        $hash = $proposal->fresh()->token_hash;

        $this->change($proposal, ['name' => '  Zora Renamed '])->assertSessionHas('status', 'The name is saved.');

        $this->assertSame('Zora Renamed', $proposal->fresh()->name);
        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->get('/teaching/my-lectures/'.$old)->assertOk();
        Mail::assertNothingSent();
        $this->assertSame(['contact_changed'], TeachingLog::pluck('action')->all());
    }

    public function test_the_same_address_in_other_case_changes_nothing(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;

        $this->change($proposal, ['email' => 'SPEAKER@Example.test'])->assertSessionHas('status', 'Nothing was changed.');

        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->assertSame('speaker@example.test', $proposal->fresh()->email);
        Mail::assertNothingSent();
    }

    public function test_nothing_changed_writes_no_log(): void
    {
        [$proposal] = $this->proposalWithToken();

        $this->change($proposal, [])->assertSessionHas('status', 'Nothing was changed.');

        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_log_lines_hold_ids_only(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test']);

        $this->change($proposal, ['email' => 'new@example.test']);

        $lines = TeachingLog::orderBy('id')->get();
        $this->assertSame(['contact_changed', 'link_renewed'], $lines->pluck('action')->all());
        $this->assertSame([null, 'address'], $lines->pluck('detail')->all());
        foreach ($lines as $line) {
            $this->assertSame($this->team->id, (int) $line->actor_id);
            $this->assertSame($proposal->id, (int) $line->lecture_proposal_id);
        }
        $this->assertStringNotContainsString('example.test', json_encode($lines->toArray()));
    }

    public function test_a_stale_hash_is_refused_and_keeps_the_typed_values(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['email' => 'old@example.test', 'name' => 'Zora Invented']);
        $hash = ProposalContact::contactHash('Zora Invented', 'old@example.test');
        $proposal->forceFill(['email' => 'someone-else@example.test'])->save();

        $this->actingAs($this->team)->put('/admin/teaching/proposals/'.$proposal->id.'/contact', ['name' => 'Typed Name', 'email' => 'typed@example.test', 'contact_hash' => $hash])
            ->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHasErrors(['contact' => ProposalWorkflow::STALE])
            ->assertSessionHasInput('email', 'typed@example.test')->assertSessionHasInput('name', 'Typed Name');

        $this->assertSame('someone-else@example.test', $proposal->fresh()->email);
        $this->assertSame('Zora Invented', $proposal->fresh()->name);
        Mail::assertNothingSent();
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_invalid_email_empty_name_too_long_and_lists_are_refused(): void
    {
        [$proposal] = $this->proposalWithToken();
        $before = $proposal->fresh()->only(['name', 'email', 'token_hash']);
        $cases = [
            ['email', ['email' => 'not an address'], 'Enter a valid e-mail address.'],
            ['email', ['email' => ''], 'Enter a valid e-mail address.'],
            ['email', ['email' => str_repeat('a', 250).'@example.test'], 'At most 255 characters.'],
            ['name', ['name' => ''], 'Enter the speaker’s name.'],
            ['name', ['name' => str_repeat('n', 151)], 'Enter the speaker’s name, at most 150 characters.'],
            ['name', ['name' => ['x']], 'Enter the speaker’s name, at most 150 characters.'],
            ['email', ['email' => ['a@example.test']], 'Enter a valid e-mail address.'],
            ['contact_hash', ['contact_hash' => ['x']], ProposalWorkflow::STALE],
        ];
        foreach ($cases as [$field, $values, $message]) {
            $this->change($proposal, $values)->assertSessionHasErrors([$field => $message]);
        }

        $this->assertSame($before, $proposal->fresh()->only(['name', 'email', 'token_hash']));
        Mail::assertNothingSent();
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_members_proposal_keeps_its_user_id(): void
    {
        $member = User::factory()->create(['email' => 'member-account@example.test']);
        [$proposal] = $this->proposalWithToken(['user_id' => $member->id, 'email' => 'old@example.test']);

        $this->change($proposal, ['email' => 'new@example.test']);

        $this->assertSame($member->id, (int) $proposal->fresh()->user_id);
        $this->assertSame('member-account@example.test', $member->fresh()->email);
    }

    public function test_a_failed_link_mail_and_a_failed_notice_show_their_messages_and_log_no_address(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test']);
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        // Only the link mail fails.
        Mail::shouldReceive('to')->once()->with('new@example.test')->andThrow(new \RuntimeException('SMTP said no to new@example.test'));
        Mail::shouldReceive('to')->once()->with('old@example.test')->andReturn(new class
        {
            public function send(): void {}
        });
        $this->change($proposal, ['email' => 'new@example.test'])
            ->assertSessionHas('status', 'The address is saved, but the e-mail with the new link could not be sent. Press “Make a new private link” to try again.')
            ->assertSessionHasNoErrors();
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertSee('The address is saved, but the e-mail with the new link could not be sent.')->assertDontSee('Not saved.');
        $this->assertSame('new@example.test', $proposal->fresh()->email);

        $this->assertSame([['An e-mail from the Teaching tab could not be sent.', ['error' => \RuntimeException::class]]], $logged);
        $this->assertStringNotContainsString('@', json_encode($logged));
    }

    public function test_a_failed_notice_shows_its_message(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test']);
        Log::shouldReceive('warning')->once()->with('An e-mail from the Teaching tab could not be sent.', ['error' => \RuntimeException::class]);
        Mail::shouldReceive('to')->once()->with('new@example.test')->andReturn(new class
        {
            public function send(): void {}
        });
        Mail::shouldReceive('to')->once()->with('old@example.test')->andThrow(new \RuntimeException('no to old@example.test'));

        $this->change($proposal, ['email' => 'new@example.test'])
            ->assertSessionHas('status', 'The address is saved and the new link was sent, but the notice to the old address could not be sent.')
            ->assertSessionHasNoErrors();
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertSee('The address is saved and the new link was sent, but the notice to the old address could not be sent.')->assertDontSee('Not saved.');
    }

    public function test_name_and_address_changed_together_save_both(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test', 'name' => 'Zora Invented']);

        $this->change($proposal, ['name' => 'Nina Newname', 'email' => 'new@example.test'])->assertSessionHasNoErrors();

        $this->assertSame('Nina Newname', $proposal->fresh()->name);
        $this->assertSame('new@example.test', $proposal->fresh()->email);
        Mail::assertSent(MyLecturesLink::class, 1);
    }

    public function test_the_address_link_mail_does_not_say_earlier_links_stopped_but_the_requested_mail_still_does(): void
    {
        $links = [['sent_on' => '3 January 2027', 'url' => 'https://example.test/teaching/my-lectures/'.str_repeat('a', 48)]];
        $team = (string) config('ern.lecture_team_email');
        $sentence = 'Links you received earlier no longer work.';
        $render = fn (string $reason) => [(new MyLecturesLink($links, $reason))->render(), view('mail.my-lectures-link-text', ['links' => $links, 'team' => $team, 'reason' => $reason])->render()];

        foreach ($render('address') as $text) {
            $this->assertStringNotContainsString($sentence, $text);
        }
        foreach ([...$render('requested'), ...$render('renewed')] as $text) {
            $this->assertStringContainsString($sentence, $text);
        }
    }

    public function test_an_address_the_mail_server_cannot_use_is_refused(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'old@example.test']);
        $this->change($proposal, ['email' => 'jörg@example.test'])->assertSessionHasErrors(['email' => 'Enter a valid e-mail address.']);
        $this->assertSame('old@example.test', $proposal->fresh()->email);
    }
}
