<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\MyLecturesLink;
use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-18: "Make a new private link". All people are invented. */
class ProposalLinkRenewTest extends TestCase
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

    private function renew(LectureProposal $proposal)
    {
        return $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/link');
    }

    private function tokenOfSent(): string
    {
        $mail = Mail::sent(MyLecturesLink::class)->first();
        $url = $mail->links[0]['url'];

        return substr($url, strlen(rtrim((string) config('app.url'), '/').'/teaching/my-lectures/'));
    }

    public function test_the_new_link_opens_the_proposal_and_the_old_one_gives_404(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['step' => 3]);

        $this->renew($proposal)->assertRedirect('/admin/teaching/proposals/'.$proposal->id)
            ->assertSessionHas('status', 'A new private link was sent to the speaker. The old link no longer works.');

        $this->get('/teaching/my-lectures/'.$old)->assertNotFound();
        $this->get('/teaching/my-lectures/'.$this->tokenOfSent())->assertOk();
    }

    public function test_it_works_at_any_step_and_after_an_outcome(): void
    {
        foreach ([[0, null], [7, null], [2, 'declined'], [3, 'withdrawn']] as [$step, $outcome]) {
            [$proposal, $old] = $this->proposalWithToken(['step' => $step, 'outcome' => $outcome, 'outcome_at' => $outcome ? now() : null]);
            $this->renew($proposal)->assertSessionHas('status');
            $this->get('/teaching/my-lectures/'.$old)->assertNotFound();
        }
    }

    public function test_the_email_goes_to_the_proposals_address_only_without_a_display_name(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'speaker@example.test', 'name' => 'Priya Invented']);

        $this->renew($proposal);

        Mail::assertSent(MyLecturesLink::class, 1);
        Mail::assertSent(MyLecturesLink::class, fn (MyLecturesLink $m) => $m->hasTo('speaker@example.test') && count($m->to) === 1 && $m->to[0]['name'] === null
            && $m->reason === 'renewed' && $m->envelope()->subject === 'Your new link to My lectures');
    }

    public function test_the_email_is_sent_at_once_not_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new MyLecturesLink([], 'renewed'));
        [$proposal] = $this->proposalWithToken();

        $this->renew($proposal);

        Mail::assertNotQueued(MyLecturesLink::class);
        Mail::assertSent(MyLecturesLink::class);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_the_email_has_no_title_name_feedback_or_notes_and_says_what_happened(): void
    {
        [$proposal] = $this->proposalWithToken(['title' => 'A secret invented title', 'name' => 'Zora Invented', 'internal_notes' => 'A private invented note']);
        ProposalFeedback::factory()->create(['lecture_proposal_id' => $proposal->id, 'body' => 'Invented feedback text']);

        $this->renew($proposal);

        $mail = Mail::sent(MyLecturesLink::class)->first();
        $team = (string) config('ern.lecture_team_email');
        foreach ([$mail->render(), view('mail.my-lectures-link-text', ['links' => $mail->links, 'team' => $team, 'reason' => 'renewed'])->render()] as $text) {
            foreach (['A secret invented title', 'Zora', 'private invented note', 'Invented feedback'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text);
            }
            $this->assertStringContainsString('The ERN lecture team made a new link to “My lectures” for your lecture proposal.', $text);
            $this->assertStringContainsString('Links you received earlier no longer work.', $text);
            $this->assertStringContainsString('Questions? Write to the lecture team at '.$team.'.', $text);
            $this->assertStringNotContainsString('If you did not ask', $text);
        }
    }

    public function test_the_token_is_not_on_the_page_in_the_session_or_in_the_flash(): void
    {
        [$proposal] = $this->proposalWithToken();
        $logFile = storage_path('logs/laravel.log');
        $before = is_file($logFile) ? filesize($logFile) : 0;

        $page = $this->renew($proposal)->assertSessionHasNoErrors();
        $token = $this->tokenOfSent();
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertStringNotContainsString($token, json_encode(DB::table('jobs')->get()));
        $this->assertStringNotContainsString($token, (string) $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->getContent());
        $this->assertStringNotContainsString($token, (string) $page->getContent());
        $this->assertSame($before, is_file($logFile) ? filesize($logFile) : 0);
    }

    public function test_the_log_line_is_link_renewed_with_ids_only(): void
    {
        [$proposal] = $this->proposalWithToken(['email' => 'speaker@example.test']);

        $this->renew($proposal);

        $line = TeachingLog::firstOrFail();
        $this->assertSame(1, TeachingLog::count());
        $this->assertSame('link_renewed', $line->action);
        $this->assertSame($this->team->id, (int) $line->actor_id);
        $this->assertSame($proposal->id, (int) $line->lecture_proposal_id);
        $this->assertNull($line->detail);
    }

    public function test_a_failed_send_still_stops_the_old_link_and_logs_no_address(): void
    {
        [$proposal, $old] = $this->proposalWithToken(['email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no to speaker@example.test'));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $this->renew($proposal)->assertSessionHas('status', 'The old link no longer works, but the e-mail could not be sent. Try again later.')
            ->assertSessionHasNoErrors();
        $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)
            ->assertSee('The old link no longer works, but the e-mail could not be sent. Try again later.')->assertDontSee('Not saved.');

        $this->assertNotSame($hash, $proposal->fresh()->token_hash);
        $this->get('/teaching/my-lectures/'.$old)->assertNotFound();
        $this->assertSame([['An e-mail from the Teaching tab could not be sent.', ['error' => \RuntimeException::class]]], $logged);
        $this->assertStringNotContainsString('speaker@', json_encode($logged));
    }

    public function test_requested_wording_of_send_me_my_link_again_is_unchanged(): void
    {
        $links = [['sent_on' => '3 January 2027', 'url' => 'https://example.test/teaching/my-lectures/'.str_repeat('a', 48)]];
        $mail = new MyLecturesLink($links);
        $this->assertSame('requested', $mail->reason);
        $team = (string) config('ern.lecture_team_email');

        foreach ([$mail->render(), view('mail.my-lectures-link-text', ['links' => $links, 'team' => $team, 'reason' => 'requested'])->render()] as $text) {
            $this->assertStringContainsString('A new link to “My lectures” was requested for this e-mail address on the website of the Esports Research Network.', $text);
            $this->assertStringContainsString('If you did not ask for a new link, nothing else has changed. Use the new link from now on. Questions? Write to the lecture team at '.$team.'.', $text);
        }
    }
}
