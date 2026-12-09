<?php

namespace Tests\Feature\Assembly;

use App\Assembly\BallotNotStored;
use App\Assembly\CastBallot;
use App\Assembly\Eligibility;
use App\Assembly\PageState;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-11: casting a ballot. Invented members only. */
class CastBallotTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private AssemblyVote $question;

    private AssemblyVote $election;

    /** @var list<AssemblyCandidate> */
    private array $candidates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->question = $this->vote($this->assembly);
        $this->election = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 2, 'position' => 2]);
        foreach ([1, 2, 3] as $i) {
            $this->candidates[] = $this->candidate($this->election, null, 'Candidate '.$i.' (example)', $i);
        }
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function caster(): CastBallot
    {
        return app(CastBallot::class);
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, AssemblyVoter::query()->count());
        $this->assertSame(0, AssemblyBallot::query()->count());
    }

    public function test_a_question_ballot_stores_yes_no_or_abstain_and_one_voter_row(): void
    {
        foreach (['yes', 'no', 'abstain'] as $answer) {
            $member = $this->voter($this->assembly);
            $this->assertNull($this->caster()->question($member, $this->question, $answer));
            $this->assertTrue(AssemblyVoter::query()->where('vote_id', $this->question->id)->where('user_id', $member->id)->exists());
        }
        $this->assertSame(3, AssemblyVoter::query()->count());
        $this->assertEqualsCanonicalizing(['yes', 'no', 'abstain'], AssemblyBallot::query()->pluck('answer')->all());
        $this->assertNull(AssemblyBallot::query()->whereNotNull('choices')->first());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) AssemblyBallot::query()->value('id'));
    }

    public function test_an_unknown_answer_is_refused_and_stores_nothing(): void
    {
        $member = $this->voter($this->assembly);
        foreach (['maybe', 'YES', 'Yes', '', ' yes', null, ['yes'], 1, true] as $answer) {
            $this->assertSame(CastBallot::CHOICE_ANSWER, $this->caster()->question($member, $this->question, $answer), var_export($answer, true));
        }
        $this->assertNothingStored();
        $this->assertNull($this->caster()->question($member, $this->question, 'yes'));
    }

    public function test_an_election_ballot_stores_the_ids_sorted(): void
    {
        $member = $this->voter($this->assembly);
        [$a, $b] = [$this->candidates[2]->id, $this->candidates[0]->id];
        $this->assertNull($this->caster()->election($member, $this->election, [(string) $a, (string) $b]));
        $ballot = AssemblyBallot::query()->sole();
        $this->assertSame(collect([$a, $b])->sort()->implode(','), $ballot->choices);
        $this->assertNull($ballot->answer);
        $this->assertSame(1, AssemblyVoter::query()->count());
    }

    public function test_an_empty_election_ballot_is_stored_as_abstain(): void
    {
        foreach ([[], null] as $input) {
            $member = $this->voter($this->assembly);
            $this->assertNull($this->caster()->election($member, $this->election, $input));
        }
        $this->assertSame(['', ''], AssemblyBallot::query()->pluck('choices')->all());
        $this->assertSame(2, AssemblyVoter::query()->count());
    }

    public function test_too_many_names_are_refused_and_store_nothing(): void
    {
        $member = $this->voter($this->assembly);
        $ids = array_map(fn ($c) => (string) $c->id, $this->candidates);
        $this->assertSame('You have 2 votes. Choose at most 2 candidates.', $this->caster()->election($member, $this->election, $ids));
        $this->assertNothingStored();
    }

    public function test_a_name_twice_is_refused_and_stores_nothing(): void
    {
        $member = $this->voter($this->assembly);
        $id = (string) $this->candidates[0]->id;
        $this->assertSame('Choose each candidate only once.', $this->caster()->election($member, $this->election, [$id, $id]));
        $this->assertSame('Choose each candidate only once.', $this->caster()->election($member, $this->election, [$id, '0'.$id]));
        $this->assertNothingStored();
    }

    public function test_a_candidate_of_another_vote_is_refused_and_stores_nothing(): void
    {
        $member = $this->voter($this->assembly);
        $other = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'position' => 3]);
        $foreign = $this->candidate($other, null, 'Elsewhere (example)');
        $this->assertSame('This candidate is not on this ballot.', $this->caster()->election($member, $this->election, [(string) $foreign->id]));
        $this->assertSame('This candidate is not on this ballot.', $this->caster()->election($member, $this->election, [(string) $this->candidates[0]->id, (string) $foreign->id]));
        $this->assertSame('This candidate is not on this ballot.', $this->caster()->election($member, $this->election, ['999999']));
        $this->assertNothingStored();
    }

    public function test_a_non_numeric_candidate_id_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        foreach ([['abc'], ['1; drop table users'], ['-1'], ['1.5'], ['12345678901'], [''], [[1]], 'text', 5, [null], [' 1']] as $input) {
            $this->assertSame(CastBallot::CHOICE_NOT_ON_BALLOT, $this->caster()->election($member, $this->election, $input), var_export($input, true));
        }
        $this->assertNothingStored();
    }

    public function test_a_question_answer_on_an_election_and_names_on_a_question_are_refused(): void
    {
        $member = $this->voter($this->assembly);
        $this->assertSame('This vote is not open.', $this->caster()->question($member, $this->election, 'yes'));
        $this->assertSame('This vote is not open.', $this->caster()->election($member, $this->question, [(string) $this->candidates[0]->id]));
        $this->assertNothingStored();
    }

    public function test_a_second_ballot_is_refused(): void
    {
        $member = $this->voter($this->assembly);
        $this->assertNull($this->caster()->question($member, $this->question, 'yes'));
        $this->assertSame('You have voted already in this vote.', $this->caster()->question($member, $this->question, 'no'));
        $this->assertSame(1, AssemblyBallot::query()->count());
        $this->assertSame(1, AssemblyVoter::query()->count());
        // Another vote is a new chance.
        $this->assertNull($this->caster()->election($member, $this->election, []));
        $this->assertSame(2, AssemblyVoter::query()->count());
    }

    public function test_a_race_that_passes_eligibility_is_stopped_by_the_key(): void
    {
        $member = $this->voter($this->assembly);
        AssemblyVoter::query()->insert(['vote_id' => $this->question->id, 'user_id' => $member->id]);
        $blind = new class extends Eligibility
        {
            public function check(User $member, AssemblyVote $vote): ?string
            {
                return null;
            }
        };
        $this->assertSame(Eligibility::VOTED, (new CastBallot($blind))->question($member, $this->question, 'yes'));
        $this->assertSame(0, AssemblyBallot::query()->count());
        $this->assertSame(1, AssemblyVoter::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function reasons(): array
    {
        $names = ['not open', 'extraordinary', 'absent', 'subject', 'excluded', 'voted'];

        return array_combine($names, array_map(fn ($name) => [$name], $names));
    }

    #[DataProvider('reasons')]
    public function test_each_refusal_reason_stores_nothing(string $reason): void
    {
        $member = $this->voter($this->assembly);
        $vote = $this->question;
        $expected = match ($reason) {
            'not open' => (function () use ($vote) {
                $vote->forceFill(['status' => AssemblyVote::CLOSED])->save();

                return Eligibility::NOT_OPEN;
            })(),
            'extraordinary' => (function () use ($member) {
                $member->forceFill(['membership_kind' => 'extraordinary'])->save();

                return Eligibility::NOT_ORDINARY;
            })(),
            'absent' => (function () use ($member) {
                AssemblyAttendance::query()->where('user_id', $member->id)->update(['left_at' => now()]);

                return Eligibility::NOT_PRESENT;
            })(),
            'subject' => (function () use ($vote, $member) {
                $vote->forceFill(['subject_user_id' => $member->id])->save();

                return Eligibility::SUBJECT;
            })(),
            'excluded' => (function () use ($vote, $member) {
                DB::table('assembly_vote_exclusions')->insert(['vote_id' => $vote->id, 'user_id' => $member->id]);

                return Eligibility::EXCLUDED;
            })(),
            'voted' => (function () use ($vote, $member) {
                AssemblyVoter::query()->insert(['vote_id' => $vote->id, 'user_id' => $member->id]);

                return Eligibility::VOTED;
            })(),
        };
        $voters = AssemblyVoter::query()->count();

        $this->assertSame($expected, $this->caster()->question($member, $vote, 'yes'));
        $this->assertSame($voters, AssemblyVoter::query()->count());
        $this->assertSame(0, AssemblyBallot::query()->count());
    }

    public function test_voters_and_ballots_counts_always_match(): void
    {
        $ids = array_map(fn ($c) => (string) $c->id, $this->candidates);
        for ($i = 0; $i < 12; $i++) {
            $member = $this->voter($this->assembly);
            $this->caster()->question($member, $this->question, ['yes', 'no', 'abstain', 'maybe'][$i % 4]);
            $this->caster()->question($member, $this->question, 'yes');
            $this->caster()->election($member, $this->election, $i % 3 === 0 ? $ids : [$ids[$i % 3]]);
            $this->caster()->election($member, $this->election, []);
            $this->assertSame(AssemblyVoter::query()->count(), AssemblyBallot::query()->count());
        }
        foreach ([$this->question, $this->election] as $vote) {
            $this->assertSame(
                AssemblyVoter::query()->where('vote_id', $vote->id)->count(),
                AssemblyBallot::query()->where('vote_id', $vote->id)->count(),
            );
        }
    }

    public function test_casting_does_not_touch_the_vote_row(): void
    {
        CarbonImmutable::setTestNow('2027-03-12 10:00:00');
        $this->question->forceFill(['updated_at' => '2027-03-12 09:00:00'])->saveQuietly();
        $before = DB::table('assembly_votes')->where('id', $this->question->id)->first();
        CarbonImmutable::setTestNow('2027-03-12 10:30:00');
        $this->caster()->question($this->voter($this->assembly), $this->question, 'yes');
        $this->assertEquals($before, DB::table('assembly_votes')->where('id', $this->question->id)->first());
    }

    public function test_casting_does_not_change_the_page_state_number(): void
    {
        $before = PageState::of($this->assembly->fresh());
        $this->caster()->question($this->voter($this->assembly), $this->question, 'yes');
        $this->caster()->election($this->voter($this->assembly), $this->election, []);
        $member = $this->voter($this->assembly);
        $after = PageState::of($this->assembly->fresh());
        $this->assertNotSame($before, $after, 'the check-ins moved it, as they should');
        $reference = PageState::of($this->assembly->fresh());
        $this->caster()->question($member, $this->question, 'no');
        $this->assertSame($reference, PageState::of($this->assembly->fresh()));
    }

    public function test_a_ballot_error_rolls_back_the_voter_row_and_the_member_can_vote_again(): void
    {
        $member = $this->voter($this->assembly);
        $fail = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$fail) {
            if ($fail && str_starts_with(strtolower($query), 'insert into "assembly_ballots"') || $fail && str_starts_with(strtolower($query), 'insert into `assembly_ballots`')) {
                throw new \PDOException('forced failure');
            }
        });
        try {
            $this->caster()->question($member, $this->question, 'yes');
            $this->fail('BallotNotStored expected');
        } catch (BallotNotStored $e) {
            $this->assertSame('The ballot was not stored.', $e->getMessage());
        }
        $this->assertNothingStored();
        $fail = false;
        $this->assertNull($this->caster()->question($member, $this->question, 'yes'));
        $this->assertSame(1, AssemblyBallot::query()->count());
        $this->assertSame(1, AssemblyVoter::query()->count());
    }
}
