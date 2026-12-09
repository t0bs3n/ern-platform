<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProgramDates;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalSpeaker;
use App\Teaching\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R3-21 (added by Claude on 8 December 2026 in the safe direction, Tobi to confirm): when a proposal with a published
 * lecture gets the outcome Withdrawn or Canceled, the public copy of that one lecture goes at once, without waiting
 * for "Publish the program". All people are invented.
 */
class ProgramPublicClearTest extends TestCase
{
    use MakesMyLectures;
    use MakesProgram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->makeTeam();
    }

    /** @return array{0: LectureSeries, 1: LectureProposal} A published series with a listed and published speaker on lecture 1, and a second one on lecture 2. */
    private function published(): array
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['name' => 'Zora Publicname', 'title' => 'An invented public lecture']);
        $this->scheduled($series, 2, ['name' => 'Ola Staying', 'title' => 'A staying invented lecture']);
        $this->publishProgram($series)->assertSessionHasNoErrors();
        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);

        return [$series, $proposal];
    }

    private function assertCleared(SeriesLecture $lecture): void
    {
        $this->assertSame([null, null, null, null, null], [$lecture->public_title, $lecture->public_speaker, $lecture->public_description, $lecture->public_level, $lecture->public_proposal_id]);
    }

    /** @return array<string, array{string}> */
    public static function clearing(): array
    {
        return ['withdrawn by the team' => ['withdrawn'], 'canceled by the team' => ['canceled']];
    }

    #[DataProvider('clearing')]
    public function test_the_team_clears_the_public_copy_of_that_lecture_at_once(string $outcome): void
    {
        [$series, $proposal] = $this->published();

        $this->move($proposal, 'outcome', ['outcome' => $outcome])->assertSessionHas('status', 'Outcome set: '.ucfirst($outcome).'. The speaker sees it in “My lectures”.'.ProgramDates::FREED_AND_PUBLIC);

        $this->assertCleared($this->lectureOf($series, 1));
        $this->assertNull($this->lectureOf($series, 1)->proposal_id);
        $this->assertSame('Ola Staying', $this->lectureOf($series, 2)->public_speaker);
        $this->assertNotNull($this->lectureOf($series, 2)->public_proposal_id);
        $pages = $this->get('/teaching/series/2031/1')->assertOk()->getContent();
        $this->assertStringNotContainsString('Zora Publicname', $pages);
        $this->assertStringNotContainsString('An invented public lecture', $pages);
        $this->assertStringContainsString('Speaker to be announced', $pages);
        // The draft and the public program agree, so nothing waits for "Publish the program".
        $this->assertStringContainsString('The public program matches this plan', $this->actingAs($this->team)->get('/admin/teaching/program?year=2031')->getContent());
        $this->assertSame(['public cleared'], TeachingLog::where('action', 'date')->where('detail', 'public cleared')->pluck('detail')->all());
    }

    #[DataProvider('clearing')]
    public function test_the_workflow_clears_it_inside_the_same_change(string $outcome): void
    {
        [$series, $proposal] = $this->published();

        $result = ProposalWorkflow::setOutcome($proposal->id, '3', null, $outcome, $this->team->id);

        $this->assertSame(['outcome' => $outcome, 'freed' => true, 'cleared' => true], $result);
        $this->assertCleared($this->lectureOf($series, 1));
        $this->assertSame($outcome, $proposal->fresh()->outcome);
    }

    public function test_a_refused_outcome_clears_nothing(): void
    {
        [$series, $proposal] = $this->published();

        $this->move($proposal, 'outcome', ['outcome' => 'declined'])->assertSessionHasErrors('outcome');
        $this->move($proposal, 'outcome', ['outcome' => 'withdrawn', 'at_step' => '1'])->assertSessionHasErrors(['proposal' => ProposalWorkflow::STALE]);

        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);
        $this->assertSame($proposal->id, (int) $this->lectureOf($series, 1)->proposal_id);
    }

    public function test_a_deferred_proposal_keeps_its_public_copy_until_the_next_publication(): void
    {
        [$series, $proposal] = $this->published();

        $this->move($proposal, 'outcome', ['outcome' => 'deferred'])->assertSessionHas('status', 'Outcome set: Deferred to next autumn. The speaker sees it in “My lectures”.'.ProgramDates::FREED);

        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);
        $this->assertNull($this->lectureOf($series, 1)->proposal_id);
        $this->assertStringContainsString('The draft differs from the public program', $this->actingAs($this->team)->get('/admin/teaching/program?year=2031')->getContent());
    }

    public function test_a_speaker_who_was_listed_then_stepped_back_withdraws_through_the_private_link(): void
    {
        [$series, $proposal] = $this->published();
        $token = ProposalLink::issue($proposal);
        $this->move($proposal, 'back')->assertSessionHas('status');
        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);
        Mail::fake();

        $this->post('/teaching/my-lectures/'.$token, ['do' => 'withdraw'])->assertSessionHasNoErrors();

        $this->assertSame('withdrawn', $proposal->fresh()->outcome);
        $this->assertCleared($this->lectureOf($series, 1));
        $this->assertSame('Ola Staying', $this->lectureOf($series, 2)->public_speaker);
        $this->assertStringNotContainsString('Zora Publicname', $this->get('/teaching/series/2031/1')->getContent());
        Mail::assertNothingSent();
    }

    public function test_the_same_through_the_member_route(): void
    {
        [$series, $proposal] = $this->published();
        $member = User::factory()->create();
        $proposal->forceFill(['user_id' => $member->id])->save();
        $this->move($proposal, 'back');

        $this->actingAs($member)->post('/teaching/my-lectures/proposals/'.$proposal->id.'/withdraw')->assertSessionHasNoErrors();

        $this->assertSame('withdrawn', $proposal->fresh()->outcome);
        $this->assertCleared($this->lectureOf($series, 1));
    }

    public function test_the_speaker_withdraw_action_clears_it_in_the_same_change(): void
    {
        [$series, $proposal] = $this->published();
        $this->move($proposal, 'back');

        $this->assertTrue(ProposalSpeaker::withdraw($proposal->fresh(), null));

        $this->assertCleared($this->lectureOf($series, 1));
        $this->assertSame(1, TeachingLog::where('detail', 'public cleared')->count());
    }

    public function test_a_refused_withdrawal_clears_nothing(): void
    {
        [$series, $proposal] = $this->published();

        // At "Scheduled" a speaker cannot withdraw.
        $this->assertFalse(ProposalSpeaker::withdraw($proposal->fresh(), null));

        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);
        $this->assertNull($proposal->fresh()->outcome);
    }

    public function test_the_public_copy_on_the_old_date_goes_when_the_draft_date_was_moved(): void
    {
        [$series, $proposal] = $this->published();
        $this->setDate($proposal, $this->lectureOf($series, 3)->id)->assertSessionHas('status', ProgramDates::CHANGED);
        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);

        $this->move($proposal, 'outcome', ['outcome' => 'canceled'])->assertSessionHas('status');

        $this->assertCleared($this->lectureOf($series, 1));
        $this->assertNull($this->lectureOf($series, 3)->proposal_id);
        $this->assertNull($this->lectureOf($series, 3)->public_speaker);
    }

    public function test_a_lecture_that_has_taken_place_keeps_its_copy(): void
    {
        [$series, $proposal] = $this->published();
        SeriesLecture::query()->whereKey($this->lectureOf($series, 1)->id)->update(['starts_at' => '2020-09-09 14:00:00']);

        $this->move($proposal, 'outcome', ['outcome' => 'canceled'])->assertSessionHas('status', 'Outcome set: Canceled. The speaker sees it in “My lectures”.');

        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);
        $this->assertSame($proposal->id, (int) $this->lectureOf($series, 1)->public_proposal_id);
        $this->assertSame(0, TeachingLog::where('detail', 'public cleared')->count());
    }

    public function test_a_proposal_without_a_public_copy_changes_nothing_public(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);
        $this->scheduled($series, 2, ['name' => 'Ola Staying']);
        $this->publishProgram($series, $this->fingerprint($series));
        SeriesLecture::query()->whereKey($this->lectureOf($series, 1)->id)->update(['public_title' => null, 'public_speaker' => null, 'public_description' => null, 'public_level' => null, 'public_proposal_id' => null]);

        $this->move($proposal, 'outcome', ['outcome' => 'withdrawn'])->assertSessionHas('status', 'Outcome set: Withdrawn. The speaker sees it in “My lectures”.'.ProgramDates::FREED);

        $this->assertSame('Ola Staying', $this->lectureOf($series, 2)->public_speaker);
        $this->assertSame(0, TeachingLog::where('detail', 'public cleared')->count());
    }

    public function test_deleting_a_stepped_back_proposal_leaves_nothing_public_on_the_lecture(): void
    {
        [$series, $proposal] = $this->published();
        // Stepped back to 0 (no outcome): the draft date is freed, the public copy still names the proposal.
        $proposal->forceFill(['step' => 0])->save();
        SeriesLecture::query()->where('proposal_id', $proposal->id)->update(['proposal_id' => null]);
        $this->assertSame('Zora Publicname', $this->lectureOf($series, 1)->public_speaker);

        ProposalDeleter::delete($proposal->id, '0', null, $this->team->id);

        $this->assertNull(LectureProposal::find($proposal->id));
        $this->assertCleared($this->lectureOf($series, 1));
        $this->assertSame('Ola Staying', $this->lectureOf($series, 2)->public_speaker);
        foreach (['/teaching/series/2031/1', '/teaching'] as $url) {
            $page = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('Zora Publicname', $page);
            $this->assertStringNotContainsString('An invented public lecture', $page);
        }
        $this->assertStringContainsString('Speaker to be announced', $this->get('/teaching/series/2031/1')->getContent());
        $this->assertStringContainsString('Speaker to be announced', $this->get('/teaching')->getContent());
    }

    public function test_deleting_a_proposal_keeps_the_public_copy_of_a_lecture_that_has_taken_place(): void
    {
        [$series, $proposal] = $this->published();
        $proposal->forceFill(['step' => 0])->save();
        SeriesLecture::query()->where('proposal_id', $proposal->id)->update(['proposal_id' => null, 'starts_at' => now()->subDays(10)]);

        ProposalDeleter::delete($proposal->id, '0', null, $this->team->id);

        $lecture = $this->lectureOf($series, 1);
        $this->assertSame('Zora Publicname', $lecture->public_speaker);
        $this->assertNull($lecture->public_proposal_id);
    }
}
