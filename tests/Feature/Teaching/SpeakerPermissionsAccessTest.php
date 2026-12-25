<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\SpeakerPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-22: who may change the permissions of a proposal. All people are invented. */
class SpeakerPermissionsAccessTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private function address(int|string $id): string
    {
        return '/teaching/my-lectures/proposals/'.$id.'/permissions';
    }

    /** @return array<string, string> */
    private function body(LectureProposal $proposal): array
    {
        return ['perm_stamp' => SpeakerPermissions::fingerprint($proposal->fresh()), 'perm_recording' => '1'];
    }

    /** @return array<string, array{list<Role>}> */
    public static function otherRoles(): array
    {
        return [
            'no role at all' => [[]], 'lecture team only' => [[Role::LectureTeam]], 'editor only' => [[Role::Editor]],
            'Database Lead only' => [[Role::DatabaseLead]], 'reviewer only' => [[Role::Reviewer]], 'admin only' => [[Role::Admin]],
            'conference team only' => [[Role::ConferenceTeam]], 'final editor only' => [[Role::FinalEditor]],
        ];
    }

    public function test_wrong_token_gives_404_and_changes_nothing(): void
    {
        [$p] = $this->proposalWithToken(['step' => 3]);
        $before = $this->snapshotOf($p);

        $this->post('/teaching/my-lectures/'.str_repeat('a', 48), ['do' => 'permissions'] + $this->body($p))
            ->assertNotFound()->assertSee('Send me my link again');

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_other_members_proposal_answers_404_and_stays_unchanged(): void
    {
        [$mine] = [LectureProposal::factory()->create(['step' => 3, 'user_id' => User::factory()->create()->id])];
        $other = User::factory()->withRoles(Role::LectureTeam, Role::Admin)->create();
        $before = $this->snapshotOf($mine);

        $this->actingAs($other)->post($this->address($mine->id), $this->body($mine))->assertNotFound();
        $this->actingAs(User::factory()->create())->post($this->address(999999), $this->body($mine))->assertNotFound();
        // A guest proposal with the same address is not theirs either.
        $guest = LectureProposal::factory()->create(['step' => 3, 'email' => $other->email]);
        $this->actingAs($other)->post($this->address($guest->id), $this->body($guest))->assertNotFound();

        $this->assertSame($before, $this->snapshotOf($mine));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_guest_on_member_route_is_sent_to_sign_in(): void
    {
        $p = LectureProposal::factory()->create(['step' => 3]);
        $before = $this->snapshotOf($p);

        $this->post($this->address($p->id), $this->body($p))->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshotOf($p));
    }

    /** @param  list<Role>  $roles */
    #[DataProvider('otherRoles')]
    public function test_user_without_member_role_gets_403_on_member_route(array $roles): void
    {
        $user = $this->withoutMemberRole(...$roles);
        $p = LectureProposal::factory()->create(['step' => 3, 'user_id' => $user->id]);
        $before = $this->snapshotOf($p);

        $this->actingAs($user)->post($this->address($p->id), $this->body($p))->assertForbidden();

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_member_route_has_the_checks_and_a_get_is_not_allowed(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('teaching.my-lectures.permissions');
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertContains('can:use-member-area', $route->gatherMiddleware());
        $this->assertSame('[0-9]{1,18}', $route->wheres['id']);

        $user = User::factory()->create();
        $p = LectureProposal::factory()->create(['step' => 3, 'user_id' => $user->id]);
        $this->actingAs($user)->get($this->address($p->id))->assertStatus(405);
        $this->actingAs($user)->post($this->address('abc'), [])->assertNotFound();
    }

    public function test_post_without_csrf_is_refused(): void
    {
        // The test run switches the check off; switch it back on, as the other 419 tests do.
        $this->app->instance('env', 'staging');
        $user = User::factory()->create();
        [$p, $token] = $this->proposalWithToken(['step' => 3, 'user_id' => $user->id]);
        $before = $this->snapshotOf($p);

        $this->actingAs($user)->post($this->address($p->id), $this->body($p))->assertStatus(419);
        $this->post('/teaching/my-lectures/'.$token, ['do' => 'permissions'] + $this->body($p))->assertStatus(419);

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame(0, TeachingLog::count());
    }
}
