<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-15: "Withdraw this proposal", through the private link and as a member. */
class MyLecturesWithdrawTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    /** @return array<string, array{bool}> */
    public static function ways(): array
    {
        return ['private link' => [true], 'member' => [false]];
    }

    /** Sends the withdrawal and returns [proposal, response]. */
    private function withdraw(bool $link, array $attrs = []): array
    {
        if ($link) {
            [$proposal, $token] = $this->proposalWithToken($attrs);

            return [$proposal, $this->post('/teaching/my-lectures/'.$token, ['do' => 'withdraw'])];
        }
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create($attrs + ['user_id' => $member->id]);

        return [$proposal, $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/withdraw')];
    }

    #[DataProvider('ways')]
    public function test_withdraw_is_allowed_at_steps_0_to_2_without_an_outcome(bool $link): void
    {
        foreach ([0, 1, 2] as $step) {
            [$proposal, $response] = $this->withdraw($link, ['step' => $step]);

            $response->assertRedirect()->assertSessionHas('status', 'Your proposal is withdrawn.');
            $proposal->refresh();
            $this->assertSame('withdrawn', $proposal->outcome);
            $this->assertNotNull($proposal->outcome_at);
            $this->assertSame($step, $proposal->step);
            $line = TeachingLog::where('lecture_proposal_id', $proposal->id)->sole();
            $this->assertSame('withdrawn', $line->action);
            $this->assertNull($line->detail);
            $link ? $this->assertNull($line->actor_id) : $this->assertSame((int) $proposal->user_id, (int) $line->actor_id);
        }
    }

    #[DataProvider('ways')]
    public function test_withdraw_is_refused_from_step_3(bool $link): void
    {
        foreach ([3, 4, 5, 6, 7] as $step) {
            [$proposal, $response] = $this->withdraw($link, ['step' => $step]);
            $before = $proposal->fresh()->getAttributes();

            $response->assertRedirect()->assertSessionHas('status', fn ($m) => str_starts_with($m, 'This proposal can no longer be withdrawn here. Write to the lecture team at '));
            $this->assertSame($before, $proposal->fresh()->getAttributes());
            $this->assertSame(0, TeachingLog::count());
        }
    }

    #[DataProvider('ways')]
    public function test_withdraw_is_refused_with_any_outcome(bool $link): void
    {
        foreach (LectureProposal::OUTCOMES as $outcome) {
            [$proposal, $response] = $this->withdraw($link, ['step' => 1, 'outcome' => $outcome, 'outcome_at' => now()->subDay()]);
            $before = $proposal->fresh()->getAttributes();

            $response->assertRedirect()->assertSessionHas('status', fn ($m) => str_contains($m, 'can no longer be withdrawn'));
            $this->assertSame($before, $proposal->fresh()->getAttributes());
        }
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('ways')]
    public function test_a_second_withdrawal_changes_nothing(bool $link): void
    {
        [$proposal, $response] = $this->withdraw($link, ['step' => 1]);
        $at = $proposal->fresh()->outcome_at;

        $this->travel(1)->hours();
        $this->post($link ? '/teaching/my-lectures/'.$this->tokenOf($proposal) : '/teaching/my-lectures/proposals/'.$proposal->id.'/withdraw', ['do' => 'withdraw']);

        $this->assertEquals($at, $proposal->fresh()->outcome_at);
        $this->assertSame(1, TeachingLog::count());
    }

    private function tokenOf(LectureProposal $proposal): string
    {
        return ProposalLink::issue($proposal);
    }

    #[DataProvider('ways')]
    public function test_withdraw_sends_no_email(bool $link): void
    {
        Mail::fake();

        $this->withdraw($link, ['step' => 0]);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_withdrawn_card_shows_the_outcome_and_no_button(): void
    {
        [$proposal, $token] = $this->proposalWithToken(['step' => 1]);

        $this->post('/teaching/my-lectures/'.$token, ['do' => 'withdraw']);

        $this->get('/teaching/my-lectures/'.$token)->assertOk()
            ->assertSee('Withdrawn')->assertSee('You withdrew this proposal.')->assertDontSee('Withdraw this proposal')
            ->assertSee('Your proposal is withdrawn.');
    }
}
