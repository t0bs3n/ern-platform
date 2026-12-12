<?php

namespace Tests\Feature\Conference;

use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesClaims;
use Tests\TestCase;

/** R4-35: who may claim an abstract and withdraw a claim. */
class AbstractClaimAccessTest extends TestCase
{
    use MakesClaims;
    use RefreshDatabase;

    private ConferenceAbstract $abstract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = $this->makeConference();
        $this->abstract = $this->makeAbstract($this->conference);
    }

    private function noRole(): User
    {
        $user = User::factory()->create();
        $user->roles()->delete();

        return $user;
    }

    public function test_a_guest_is_sent_to_sign_in_on_claim_and_withdraw(): void
    {
        $claim = $this->makeClaim($this->makeMember(), $this->abstract);

        $this->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id, 'author' => '0'])->assertRedirect('/members/sign-in');
        $this->delete('/members/profile/abstract-claims/'.$claim->id)->assertRedirect('/members/sign-in');
        $this->assertSame(1, ConferenceAbstractClaim::count());
    }

    public function test_an_account_without_the_member_role_gets_403_on_claim_and_withdraw(): void
    {
        $outsider = $this->noRole();
        $unapproved = User::factory()->unapproved()->create();
        $claim = $this->makeClaim($this->makeMember(), $this->abstract);

        foreach ([$outsider, $unapproved] as $user) {
            $this->actingAs($user)->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id, 'author' => '0'])->assertForbidden();
            $this->actingAs($user)->delete('/members/profile/abstract-claims/'.$claim->id)->assertForbidden();
        }
        $this->assertSame(1, ConferenceAbstractClaim::count());
        // The page shows them no card.
        $this->actingAs($outsider)->get('/conferences/claimconf/abstracts/'.$this->abstract->id)->assertOk()->assertDontSee('Is this your abstract?');
    }

    public function test_another_member_cannot_withdraw_a_claim_and_gets_404(): void
    {
        $owner = $this->makeMember();
        $claim = $this->makeClaim($owner, $this->abstract);

        $this->actingAs($this->makeMember())->delete('/members/profile/abstract-claims/'.$claim->id)->assertNotFound();
        $this->actingAs($this->makeMember())->delete('/members/profile/abstract-claims/999999')->assertNotFound();
        $this->actingAs($owner)->delete('/members/profile/abstract-claims/abc')->assertNotFound();
        $this->assertModelExists($claim);
    }

    public function test_another_member_does_not_see_a_claim_on_the_abstract_page_or_profile(): void
    {
        $owner = $this->makeMember(['first_name' => 'Ottilie', 'last_name' => 'Ownerton']);
        $this->makeClaim($owner, $this->abstract, 0, ConferenceAbstractClaim::OPEN, 'My private note');
        $other = $this->makeMember();

        $this->actingAs($other)->get('/conferences/claimconf/abstracts/'.$this->abstract->id)->assertOk()
            ->assertSee('This is my abstract')->assertDontSee('You claimed this abstract')->assertDontSee('My private note')->assertDontSee('Ownerton');
        $this->actingAs($other)->get('/members/profile')->assertDontSee('Abstracts I claimed')->assertDontSee('My private note');
        $this->actingAs($other)->get('/members/profile/data')->assertOk()->assertJsonPath('abstract_claims', []);
    }

    public function test_no_member_id_in_the_claim_form_is_used(): void
    {
        $me = $this->makeMember();
        $victim = $this->makeMember();

        $this->actingAs($me)->post('/members/profile/abstract-claims', ['abstract' => $this->abstract->id, 'author' => '0', 'user_id' => $victim->id, 'member' => $victim->id])->assertSessionHasNoErrors();

        $this->assertSame($me->id, ConferenceAbstractClaim::firstOrFail()->user_id);
        $this->assertSame(0, $victim->abstractClaims()->count());
    }
}
