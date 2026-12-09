<?php

namespace Tests\Feature\Assembly;

use App\Assembly\CastBallot;
use App\Assembly\Tally;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R8-11: the counts of a vote. Counts only. */
class TallyTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
    }

    public function test_a_question_with_no_ballots_counts_zero(): void
    {
        $vote = $this->vote($this->assembly);
        $this->assertSame(['yes' => 0, 'no' => 0, 'abstain' => 0, 'ballots' => 0, 'unknown' => 0], (new Tally)->forVote($vote));
    }

    public function test_a_question_counts_each_answer(): void
    {
        $vote = $this->vote($this->assembly);
        foreach (['yes', 'yes', 'no', 'abstain', 'yes'] as $answer) {
            app(CastBallot::class)->question($this->voter($this->assembly), $vote, $answer);
        }
        $other = $this->vote($this->assembly, AssemblyVote::OPEN, ['position' => 2]);
        app(CastBallot::class)->question($this->voter($this->assembly), $other, 'no');

        $this->assertSame(['yes' => 3, 'no' => 1, 'abstain' => 1, 'ballots' => 5, 'unknown' => 0], (new Tally)->forVote($vote));
        $this->assertSame(['yes' => 0, 'no' => 1, 'abstain' => 0, 'ballots' => 1, 'unknown' => 0], (new Tally)->forVote($other));
    }

    public function test_an_election_counts_each_candidate_and_empty_ballots(): void
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 2]);
        [$a, $b, $c] = [$this->candidate($vote, null, 'A (example)', 1)->id, $this->candidate($vote, null, 'B (example)', 2)->id, $this->candidate($vote, null, 'C (example)', 3)->id];
        $cast = fn ($ids) => app(CastBallot::class)->election($this->voter($this->assembly), $vote, array_map('strval', $ids));
        $cast([$a, $b]);
        $cast([$b, $a]);
        $cast([$b]);
        $cast([]);
        $cast([]);

        $this->assertSame(['votes' => [$a => 2, $b => 3, $c => 0], 'empty' => 2, 'ballots' => 5, 'unknown' => 0], (new Tally)->forVote($vote));
    }

    public function test_a_candidate_without_votes_counts_zero(): void
    {
        $vote = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1]);
        $a = $this->candidate($vote, null, 'A (example)')->id;
        $this->assertSame(['votes' => [$a => 0], 'empty' => 0, 'ballots' => 0, 'unknown' => 0], (new Tally)->forVote($vote));
    }

    public function test_the_tally_holds_no_ballot_id(): void
    {
        $vote = $this->vote($this->assembly);
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'yes');
        $json = json_encode((new Tally)->forVote($vote));
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{32}/', (string) $json);
        $this->assertSame(['yes', 'no', 'abstain', 'ballots', 'unknown'], array_keys((new Tally)->forVote($vote)));
    }

    public function test_an_answer_or_a_name_outside_the_vote_counts_as_unknown(): void
    {
        $vote = $this->vote($this->assembly);
        app(CastBallot::class)->question($this->voter($this->assembly), $vote, 'yes');
        DB::table('assembly_ballots')->insert(['id' => bin2hex(random_bytes(16)), 'vote_id' => $vote->id, 'answer' => 'maybe', 'choices' => null]);
        $this->assertSame(['yes' => 1, 'no' => 0, 'abstain' => 0, 'ballots' => 2, 'unknown' => 1], (new Tally)->forVote($vote));

        $election = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 1, 'position' => 2]);
        $a = $this->candidate($election, null, 'A (example)')->id;
        DB::table('assembly_ballots')->insert(['id' => bin2hex(random_bytes(16)), 'vote_id' => $election->id, 'answer' => null, 'choices' => $a.',999999']);
        $this->assertSame(['votes' => [$a => 1], 'empty' => 0, 'ballots' => 1, 'unknown' => 1], (new Tally)->forVote($election));
    }
}
