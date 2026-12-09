<?php

namespace Tests\Feature\Assembly;

use App\Models\Assembly;
use App\Models\AssemblyBallot;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-13: who reaches the ballot address. Every refusal stores nothing. Invented members only. */
class MemberBallotAccessTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private AssemblyVote $vote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->vote = $this->vote($this->assembly);
    }

    private function address(): string
    {
        return '/members/assemblies/'.$this->assembly->id.'/votes/'.$this->vote->id.'/ballot';
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, AssemblyBallot::query()->count());
        $this->assertSame(0, AssemblyVoter::query()->count());
    }

    public function test_guest_is_sent_to_sign_in(): void
    {
        $this->post($this->address(), ['ballot_answer' => 'yes'])->assertRedirect('/members/sign-in');
        $this->assertNothingStored();
    }

    public function test_unapproved_account_gets_403(): void
    {
        $member = User::factory()->unapproved()->ordinary()->create();
        $this->attend($this->assembly, $member);

        $this->actingAs($member)->post($this->address(), ['ballot_answer' => 'yes'])->assertForbidden();
        $this->assertNothingStored();
    }

    public function test_ended_membership_gets_403(): void
    {
        $member = User::factory()->ordinary()->create(['membership_ended_at' => now()]);
        $this->attend($this->assembly, $member);

        $this->actingAs($member)->post($this->address(), ['ballot_answer' => 'yes'])->assertForbidden();
        $this->assertNothingStored();
    }

    public function test_get_on_ballot_address_is_405(): void
    {
        $this->actingAs($this->voter($this->assembly))->get($this->address())->assertStatus(405);
        $this->assertNothingStored();
    }

    public function test_non_numeric_ids_answer_404(): void
    {
        $member = $this->voter($this->assembly);

        $this->actingAs($member)->post('/members/assemblies/abc/votes/'.$this->vote->id.'/ballot', ['ballot_answer' => 'yes'])->assertNotFound();
        $this->actingAs($member)->post('/members/assemblies/'.$this->assembly->id.'/votes/abc/ballot', ['ballot_answer' => 'yes'])->assertNotFound();
        $this->assertNothingStored();
    }
}
