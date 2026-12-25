<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\ProposalNews;
use App\Models\LectureProposal;
use App\Models\ProposalFeedback;
use App\Models\User;
use App\Teaching\ProposalNews as News;
use App\Teaching\ProposalStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-19: the "News about your lecture proposal" e-mail. No private link, nothing renewed. All people are invented. */
class ProposalNewsMailTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create(['first_name' => 'Teamperson', 'email' => 'teamperson@example.test']);
        Mail::fake();
    }

    private function act(LectureProposal $p, string $action, array $extra = [])
    {
        $p = $p->fresh();

        return $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$p->id.'/'.$action, $extra + ['at_step' => (string) $p->step, 'at_outcome' => (string) $p->outcome]);
    }

    private function mailText(ProposalNews $mail): array
    {
        // The mailable's own text part: the view it names, with the data it passes.
        $content = $mail->content();
        $this->assertSame('mail.proposal-news-text', $content->text);

        return [$mail->render(), view($content->text, $content->with)->render()];
    }

    public function test_feedback_sends_one_news_mail_to_the_address_only_without_display_name(): void
    {
        $proposal = LectureProposal::factory()->create(['email' => 'speaker@example.test', 'name' => 'Priya Invented']);

        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => 'Invented text.']);

        Mail::assertSent(ProposalNews::class, 1);
        Mail::assertSent(ProposalNews::class, fn (ProposalNews $m) => $m->hasTo('speaker@example.test') && count($m->to) === 1 && $m->to[0]['name'] === null
            && $m->kind === 'feedback' && $m->envelope()->subject === 'News about your lecture proposal');
    }

    public function test_the_mail_has_no_private_link_names_the_plain_page_and_renews_nothing(): void
    {
        config(['app.url' => 'https://staging.example.test']);
        [$proposal, $old] = $this->proposalWithToken();
        $hash = $proposal->fresh()->token_hash;

        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => 'Invented text.']);

        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->get('/teaching/my-lectures/'.$old)->assertOk();
        $mail = Mail::sent(ProposalNews::class)->first();
        foreach ($this->mailText($mail) as $text) {
            $this->assertStringContainsString('https://staging.example.test/teaching/my-lectures', $text);
            $this->assertStringNotContainsString('/teaching/my-lectures/', $text);
            $this->assertStringNotContainsString($old, $text);
            $this->assertStringContainsString('Send me my link again', $text);
            $this->assertStringContainsString('Questions? Write to the lecture team at '.config('ern.lecture_team_email').'.', $text);
        }
    }

    public function test_the_mail_holds_no_feedback_notes_title_name_owner_or_team_member(): void
    {
        $owner = User::factory()->create(['first_name' => 'Ownerperson', 'email' => 'ownerperson@example.test']);
        $proposal = LectureProposal::factory()->create(['title' => 'A secret invented title', 'name' => 'Zora Invented', 'internal_notes' => 'A private invented note', 'owner_id' => $owner->id]);
        LectureProposal::factory()->create(['title' => 'Another proposal title']);
        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => 'Invented feedback text']);

        $mail = Mail::sent(ProposalNews::class)->first();
        foreach ($this->mailText($mail) as $text) {
            foreach (['A secret invented title', 'Zora', 'private invented note', 'Invented feedback', 'Ownerperson', 'ownerperson@', 'Teamperson', 'teamperson@', 'Another proposal'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text);
            }
            $this->assertStringContainsString('The lecture team has written feedback on your proposal.', $text);
            $this->assertStringNotContainsString('The status of your proposal is now', $text);
        }
    }

    public function test_moving_to_selected_sends_one_mail(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $this->act($proposal, 'next')->assertSessionHas('status');

        Mail::assertSent(ProposalNews::class, 1);
        $mail = Mail::sent(ProposalNews::class)->first();
        $this->assertSame('selected', $mail->kind);
        foreach ($this->mailText($mail) as $text) {
            $this->assertStringContainsString('The lecture team has selected your proposal for the autumn series. We will agree a date with you.', $text);
            $this->assertStringContainsString('The status of your proposal is now: Selected.', $text);
        }
    }

    public function test_moving_back_to_selected_sends_none(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 3]);

        $this->act($proposal, 'back');

        $this->assertSame(2, (int) $proposal->fresh()->step);
        Mail::assertNothingSent();
    }

    public function test_other_steps_send_none(): void
    {
        foreach ([0, 2, 3, 4, 5] as $step) {
            $proposal = LectureProposal::factory()->create(['step' => $step]);
            $this->act($proposal, 'next')->assertSessionHas('status');
            $this->assertSame($step + 1, (int) $proposal->fresh()->step);
        }
        Mail::assertNothingSent();
    }

    /** @return array<string, array{string, string}> */
    public static function outcomes(): array
    {
        return [
            'needs changes' => ['needs_changes', 'The lecture team asks you to revise the proposal. Open My lectures to see whether there is feedback, then send it again.'],
            'declined' => ['declined', 'The proposal was not selected for this autumn. Thank you for offering it. If the team wrote feedback, you find it in My lectures.'],
            'deferred' => ['deferred', ProposalStatus::OUTCOME_MESSAGES['deferred']],
            'canceled' => ['canceled', ProposalStatus::OUTCOME_MESSAGES['canceled']],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_each_of_the_four_outcomes_sends_one_mail_with_its_sentence(string $outcome, string $sentence): void
    {
        $proposal = LectureProposal::factory()->create(['step' => $outcome === 'canceled' ? 3 : 1]);

        $this->act($proposal, 'outcome', ['outcome' => $outcome])->assertSessionHas('status');

        Mail::assertSent(ProposalNews::class, 1);
        $mail = Mail::sent(ProposalNews::class)->first();
        $this->assertSame($outcome, $mail->kind);
        foreach ($this->mailText($mail) as $text) {
            $this->assertStringContainsString($sentence, $text);
            $this->assertStringContainsString('The status of your proposal is now: '.ProposalStatus::OUTCOME_LABELS[$outcome].'.', $text);
        }
    }

    public function test_withdrawn_set_by_the_team_sends_none(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $this->act($proposal, 'outcome', ['outcome' => 'withdrawn'])->assertSessionHas('status');

        $this->assertSame('withdrawn', $proposal->fresh()->outcome);
        Mail::assertNothingSent();
    }

    public function test_reopen_sends_none(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1, 'outcome' => 'declined', 'outcome_at' => now()]);

        $this->act($proposal, 'reopen');

        $this->assertNull($proposal->fresh()->outcome);
        Mail::assertNothingSent();
    }

    public function test_owner_and_notes_send_none(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $this->actingAs($this->team)->put('/admin/teaching/proposals/'.$proposal->id.'/owner', ['owner_id' => $this->team->id]);
        $this->actingAs($this->team)->put('/admin/teaching/proposals/'.$proposal->id.'/notes', ['internal_notes' => 'Invented.', 'notes_hash' => hash('sha256', '')]);

        Mail::assertNothingSent();
    }

    public function test_the_speakers_own_withdrawal_sends_none_by_private_link_and_member_route(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);
        $this->post('/teaching/my-lectures/'.$token, ['do' => 'withdraw']);
        $this->assertSame('withdrawn', $proposal->fresh()->outcome);

        $member = User::factory()->create();
        $mine = LectureProposal::factory()->create(['user_id' => $member->id, 'step' => 1]);
        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$mine->id.'/withdraw');
        $this->assertSame('withdrawn', $mine->fresh()->outcome);

        Mail::assertNothingSent();
    }

    public function test_a_revision_sends_none(): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id, 'step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => now()]);

        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/revise', $this->revision());

        $this->assertNull($proposal->fresh()->outcome);
        Mail::assertNothingSent();
    }

    public function test_a_refused_or_stale_change_sends_none(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);
        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/next', ['at_step' => '0', 'at_outcome' => '']);
        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/outcome', ['outcome' => 'declined', 'at_step' => '4', 'at_outcome' => '']);
        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/outcome', ['outcome' => 'canceled', 'at_step' => '1', 'at_outcome' => '']);
        $this->actingAs($this->team)->post('/admin/teaching/proposals/'.$proposal->id.'/outcome', ['outcome' => 'nonsense', 'at_step' => '1', 'at_outcome' => '']);

        $this->assertSame(1, (int) $proposal->fresh()->step);
        $this->assertNull($proposal->fresh()->outcome);
        Mail::assertNothingSent();
    }

    public function test_the_mail_is_sent_not_queued_and_the_jobs_table_stays_empty(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $this->act($proposal, 'next');

        Mail::assertNotQueued(ProposalNews::class);
        Mail::assertSent(ProposalNews::class);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNotInstanceOf(ShouldQueue::class, new ProposalNews('feedback'));
    }

    public function test_a_failed_send_keeps_the_change_shows_the_notice_and_logs_no_address(): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1, 'email' => 'speaker@example.test']);
        $hash = $proposal->fresh()->token_hash;
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no to speaker@example.test'));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $this->act($proposal, 'next')->assertSessionHas('mail_failed', true)->assertSessionHas('status', 'Moved to: Selected.');

        $this->assertSame(2, (int) $proposal->fresh()->step);
        $this->assertSame($hash, $proposal->fresh()->token_hash);
        $this->assertSame([['A "News about your lecture proposal" e-mail could not be sent.', ['proposal' => $proposal->id, 'kind' => 'selected', 'error' => \RuntimeException::class]]], $logged);
        $this->assertStringNotContainsString('speaker@', json_encode($logged));
        $this->assertStringContainsString('The e-mail could not be sent.', (string) $this->actingAs($this->team)->get('/admin/teaching/proposals/'.$proposal->id)->getContent());
    }

    public function test_the_notice_shows_after_a_failed_feedback_mail_and_not_after_a_good_one(): void
    {
        $proposal = LectureProposal::factory()->create();
        $good = $this->actingAs($this->team)->followingRedirects()->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => 'Invented one.']);
        $good->assertDontSee('The e-mail could not be sent.');

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('down'));
        $bad = $this->actingAs($this->team)->followingRedirects()->post('/admin/teaching/proposals/'.$proposal->id.'/feedback', ['feedback' => 'Invented two.']);

        $bad->assertSee('The e-mail could not be sent.');
        $this->assertSame(2, ProposalFeedback::count());
    }

    public function test_the_mail_views_have_no_raw_output(): void
    {
        foreach (['proposal-news', 'proposal-news-text'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/mail/'.$view.'.blade.php')));
        }
    }

    public function test_an_unknown_kind_is_refused_by_the_mailable(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProposalNews('<b>made up</b>');
    }

    public function test_every_kind_has_a_sentence_and_the_events_map_to_kinds(): void
    {
        foreach (array_keys(News::KINDS) as $kind) {
            $this->assertNotSame('', News::sentence($kind));
            $this->assertTrue(News::isKind($kind));
        }
        $this->assertSame('selected', News::forStep(1, 2));
        $this->assertNull(News::forStep(2, 3));
        $this->assertNull(News::forStep(3, 2));
        $this->assertNull(News::forOutcome('withdrawn'));
        $this->assertFalse(News::isKind('withdrawn'));
    }
}
