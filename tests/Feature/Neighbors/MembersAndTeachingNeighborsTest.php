<?php

namespace Tests\Feature\Neighbors;

use App\Enums\Role;
use App\Members\EndMembership;
use App\Members\ErasureList;
use App\Members\MailingSender;
use App\Models\LectureProposal;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\MembershipDecision;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Models\TeamMember;
use App\Models\User;
use App\Press\FeedItem;
use App\Press\PressCollector;
use App\Teaching\ProgramDates;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalWorkflow;
use App\Teaching\ReapplyWithdrawals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use ReflectionMethod;
use Tests\Feature\Teaching\MakesProgram;
use Tests\Support\MakesPressSources;
use Tests\TestCase;

/** R1-84: a step for one member, mailing, source, series or proposal finds nothing of another one. Invented people only. */
class MembersAndTeachingNeighborsTest extends TestCase
{
    use MakesPressSources;
    use MakesProgram;
    use RefreshDatabase;

    public function test_the_end_of_a_membership_notes_only_the_own_application(): void
    {
        [$neighbor, $member] = User::factory()->count(2)->create();
        foreach ([$neighbor, $member] as $i => $person) {
            (new MembershipDecision)->forceFill(['application_id' => 71 + $i, 'decision' => MembershipDecision::APPROVED, 'member_id' => $person->id,
                'applied_at' => '2026-10-01', 'agreed_at' => '2026-10-01 10:00:00'])->save();
        }
        $list = Mockery::mock(ErasureList::class)->shouldIgnoreMissing();
        $list->shouldReceive('applicationHash')->andReturnUsing(fn (int $id): string => 'application '.$id);
        $list->shouldReceive('append')->once()->withArgs(fn (User $who, $at, array $applications): bool => $who->id === $member->id && $applications === ['application 72']);
        $this->app->instance(ErasureList::class, $list);

        app(EndMembership::class)(User::factory()->withRoles(Role::Admin)->create(), $member);

        $this->assertNotNull($member->fresh()->membership_ended_at);
    }

    public function test_a_mailing_looks_only_at_its_own_failures(): void
    {
        [$first, $second] = User::factory()->count(2)->create();
        $mailings = [];
        foreach ([1, 2] as $n) {
            $mailings[$n] = (new MemberMailing)->fill(['subject' => 'News (invented)', 'body' => 'Words'])
                ->forceFill(['kind' => MemberMailing::KIND_GENERAL, 'status' => MemberMailing::SENDING, 'started_at' => now(), 'cursor_user_id' => $second->id]);
            $mailings[$n]->save();
        }
        $fail = fn (int $n, User $who, string $reason) => (new MemberMailingFailure)->forceFill(['mailing_id' => $mailings[$n]->id, 'user_id' => $who->id, 'reason' => $reason])->save();
        $asked = fn (): bool => (new ReflectionMethod(MailingSender::class, 'lastWasListed'))->invoke(app(MailingSender::class), $mailings[2]);

        $fail(1, $second, MemberMailingFailure::UNUSABLE);
        $this->assertFalse($asked());
        // The second member got this e-mail, although an earlier one went to them by post.
        MemberMailingFailure::query()->delete();
        $fail(2, $first, MemberMailingFailure::UNUSABLE);
        $fail(1, $second, MemberMailingFailure::BY_POST);
        $this->assertFalse($asked());
        $fail(2, $second, MemberMailingFailure::BY_POST);
        $this->assertTrue($asked());
    }

    public function test_the_about_us_entry_of_somebody_else_is_not_mine(): void
    {
        [$neighbor, $me] = User::factory()->count(2)->create();
        (new TeamMember)->forceFill(['group' => 'volunteer', 'name' => 'Foreign Neighbor', 'role_title' => 'Example', 'user_id' => $neighbor->id])->save();

        $this->assertTrue(TeamMember::linkedTo($neighbor) && TeamMember::shownPubliclyOf($neighbor));
        $this->assertFalse(TeamMember::linkedTo($me) || TeamMember::shownPubliclyOf($me));
    }

    public function test_the_same_headline_can_come_from_two_sources(): void
    {
        $item = new FeedItem('Headline (example)', 'https://press.example.org/1', CarbonImmutable::now(), null, hash('sha256', 'guid'), hash('sha256', 'url'));
        $store = fn (PressSource $source): array => (new ReflectionMethod(PressCollector::class, 'store'))->invoke(app(PressCollector::class), $source, [$item], CarbonImmutable::now());
        [$other, $mine] = [$this->makeSource(), $this->makeSource()];

        $this->assertSame([1, 0, 0], $store($other));
        $this->assertSame([1, 0, 0], $store($mine));
        $this->assertSame([0, 1, 0], $store($mine));
        $this->assertSame(2, PressItem::query()->count());
    }

    public function test_a_proposal_gets_a_date_of_its_own_series_and_the_program_of_one_series_is_published(): void
    {
        $this->makeTeam();
        $other = $this->seriesWithLectures(2031);
        $mine = $this->seriesWithLectures(2032);
        $this->scheduled($other, 1);
        $proposal = $this->scheduled($mine, null);

        $this->assertTrue(ProgramDates::takeFirstFree($proposal, null, now()));
        $this->assertSame($mine->id, SeriesLecture::query()->where('proposal_id', $proposal->id)->sole()->lecture_series_id);

        $this->publishProgram($mine)->assertSessionHasNoErrors();
        $this->assertSame([$proposal->id], SeriesLecture::query()->whereNotNull('public_proposal_id')->pluck('public_proposal_id')->all());
    }

    public function test_the_links_and_the_feedback_of_another_proposal_do_not_count(): void
    {
        $this->makeTeam();
        $series = $this->seriesWithLectures();
        $dated = $this->scheduled($series, 1);
        $withUnit = LectureProposal::factory()->create();
        TeachingUnit::factory()->create()->forceFill(['lecture_proposal_id' => $withUnit->id])->save();
        $proposal = LectureProposal::factory()->create();

        $this->assertTrue(ProposalDeleter::hasLinks($dated) && ProposalDeleter::hasLinks($withUnit));
        $this->assertFalse(ProposalDeleter::hasLinks($proposal));

        $this->assertTrue(ProposalWorkflow::addFeedback($dated->id, 'The same invented words.', $this->team->id));
        $this->assertTrue(ProposalWorkflow::addFeedback($proposal->id, 'The same invented words.', $this->team->id));
    }

    public function test_a_withdrawal_after_a_restore_reaches_the_unit_of_this_proposal(): void
    {
        $units = [];
        foreach ([0, 1] as $i) {
            $proposals[$i] = LectureProposal::factory()->create();
            $proposals[$i]->forceFill(['perm_recording' => true])->save();
            $units[$i] = TeachingUnit::factory()->create();
            $units[$i]->forceFill(['lecture_proposal_id' => $proposals[$i]->id, 'permission_recording' => true])->save();
        }

        $done = app(ReapplyWithdrawals::class)([['time' => now()->getTimestamp(), 'kind' => 'proposal', 'id' => $proposals[1]->id,
            'created' => $proposals[1]->created_at->getTimestamp(), 'permission' => 'rec', 'by' => 'speaker']], now()->subHour());

        $this->assertSame(['units' => 1, 'proposals' => 1], $done);
        $this->assertSame([true, false], [$units[0]->fresh()->permission_recording, $units[1]->fresh()->permission_recording]);
    }
}
