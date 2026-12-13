<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstractClaim;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesClaims;
use Tests\TestCase;

/** R4-35: who may use the three addresses of "Author claims" in the Conference tab. */
class ConferenceClaimAccessTest extends TestCase
{
    use MakesClaims;
    use RefreshDatabase;

    /** @return array<string, array{string, string}> method, address ({id} the claim) */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/conference/claimconf/claims'],
            'confirm' => ['post', '/admin/conference/claimconf/claims/{id}/confirm'],
            'refuse' => ['post', '/admin/conference/claimconf/claims/{id}/refuse'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = $this->makeConference();
        $this->makeClaim($this->makeMember(), $this->makeAbstract($this->conference, 'The standing claim'));
    }

    private function claimId(): int
    {
        return (int) ConferenceAbstractClaim::query()->orderBy('id')->value('id');
    }

    private function send(?User $user, string $method, string $address, int|string|null $id = null): TestResponse
    {
        $address = str_replace('{id}', (string) ($id ?? $this->claimId()), $address);
        $body = $method === 'post' ? ['reason' => 'No.'] : [];

        return ($user ? $this->actingAs($user) : $this)->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([ConferenceAbstractClaim::orderBy('id')->get()->toArray(), ContentLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_the_conference_team_and_an_admin_pass(string $method, string $address): void
    {
        // The claims are the members' own, so the deciding user is somebody else.
        foreach ([Role::ConferenceTeam, Role::Admin] as $role) {
            $claim = $this->makeClaim($this->makeMember(), $this->makeAbstract($this->conference, 'T '.$role->value));
            $this->send(User::factory()->withRoles($role)->create(), $method, $address, $claim->id)->assertSessionHasNoErrors()->assertStatus($method === 'get' ? 200 : 302);
        }
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address): void
    {
        $before = $this->snapshot();
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_conference_team_member_is_refused(string $method, string $address): void
    {
        $before = $this->snapshot();
        $this->send(User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(), $method, $address)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_claim_of_another_conference_answers_404(): void
    {
        $other = $this->makeConference('otherconf');
        $claim = $this->makeClaim($this->makeMember(), $this->makeAbstract($other));
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $before = $this->snapshot();

        $this->actingAs($team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/confirm')->assertNotFound();
        $this->actingAs($team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/refuse', ['reason' => 'No.'])->assertNotFound();
        // A missing or too long reason does not change the answer: the claim is looked up first.
        $this->actingAs($team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/refuse', ['reason' => ''])->assertNotFound();
        $this->actingAs($team)->post('/admin/conference/claimconf/claims/'.$claim->id.'/refuse', ['reason' => str_repeat('r', 501)])->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/nosuchconf/claims')->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_unknown_or_non_numeric_claim_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        foreach (['999999', 'abc', '1.5'] as $id) {
            $this->actingAs($team)->post('/admin/conference/claimconf/claims/'.$id.'/confirm')->assertNotFound();
            $this->actingAs($team)->post('/admin/conference/claimconf/claims/'.$id.'/refuse', ['reason' => 'No.'])->assertNotFound();
        }
    }

    public function test_get_on_confirm_and_refuse_is_not_allowed(): void
    {
        $id = $this->claimId();
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->get('/admin/conference/claimconf/claims/'.$id.'/confirm')->assertStatus(405);
        $this->actingAs($team)->get('/admin/conference/claimconf/claims/'.$id.'/refuse')->assertStatus(405);
        $this->assertSame('open', ConferenceAbstractClaim::find($id)->status);
    }

    public function test_the_conference_list_is_not_given_to_a_user_who_can_only_see_the_tab(): void
    {
        // A role that opens the Conference tab but may not manage it gets no claims page.
        $this->actingAs(User::factory()->withRoles(Role::Reviewer)->create())->get('/admin/conference/'.$this->conference->slug.'/claims')->assertForbidden();
        $this->assertInstanceOf(Conference::class, $this->conference);
    }
}
