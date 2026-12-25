<?php

namespace Tests\Feature\Assembly;

use App\Assembly\BallotNotStored;
use App\Assembly\CastBallot;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A test that takes a table away: MySQL ends the transaction of RefreshDatabase then, so this class builds its own database. */
class BallotDatabaseAwayTest extends TestCase
{
    use DatabaseMigrations;
    use MakesAssemblies;

    /** R8-41: the database fails during the ballot and again for the page after it. The log then names the member, so never the choice. */
    public function test_a_database_that_stays_away_writes_no_choice_of_an_election_into_the_log(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $election = $this->vote($assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 2]);
        $this->mock(CastBallot::class, fn ($mock) => $mock->shouldReceive('election')->andThrow(new BallotNotStored));
        foreach (['Ada Alpha (example)', 'Ben Beta (example)', 'Cy Gamma (example)'] as $i => $name) {
            $candidate = $this->candidate($election, null, $name, $i + 1);
            DB::table('assembly_candidates')->where('id', $candidate->id)->update(['id' => 7700 + $i]);
        }
        $logged = '';
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged .= $e->message.json_encode($e->context, JSON_PARTIAL_OUTPUT_ON_ERROR).($e->context['exception'] ?? '')."\n";
        });
        $member = $this->voter($assembly);
        Schema::rename('assembly_candidates', 'assembly_candidates_away');

        try {
            $this->actingAs($member)->post('/members/assemblies/'.$assembly->id.'/votes/'.$election->id.'/ballot', ['ballot_end' => 'end', 'ballot_candidates' => ['7700', '7702']])->assertStatus(500);
        } finally {
            Schema::rename('assembly_candidates_away', 'assembly_candidates');
        }

        $this->assertStringContainsString('assembly_candidates', $logged, 'the second failure is logged');
        $this->assertDoesNotMatchRegularExpression('/770[0-2]/', $logged);
    }
}
