<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-15: access to the two member addresses, for every role and every other member. */
class MyLecturesAccessTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function actions(): array
    {
        return ['withdraw' => ['withdraw'], 'revise' => ['revise']];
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

    private function address(string $action, int|string $id): string
    {
        return '/teaching/my-lectures/proposals/'.$id.'/'.$action;
    }

    private function mine(User $user): LectureProposal
    {
        return LectureProposal::factory()->create(['user_id' => $user->id, 'step' => 1, 'outcome' => $this->needsChangesFor($user), 'outcome_at' => now()]);
    }

    private function needsChangesFor(User $user): string
    {
        return 'needs_changes';
    }

    #[DataProvider('actions')]
    public function test_a_guest_is_sent_to_sign_in(string $action): void
    {
        $proposal = LectureProposal::factory()->create(['step' => 1]);

        $this->post($this->address($action, $proposal->id), $this->revision())->assertRedirect('/members/sign-in');

        $this->assertNull($proposal->fresh()->outcome);
        $this->assertSame(0, TeachingLog::count());
    }

    /** @param  list<Role>  $roles */
    #[DataProvider('actions')]
    public function test_a_signed_in_user_without_the_member_role_is_refused_with_403(string $action): void
    {
        foreach (self::otherRoles() as [$roles]) {
            $user = $this->withoutMemberRole(...$roles);
            // Even the owner of the proposal: the role is checked first.
            $proposal = LectureProposal::factory()->create(['user_id' => $user->id, 'step' => 1]);
            $before = $proposal->fresh()->getAttributes();

            $this->actingAs($user)->post($this->address($action, $proposal->id), $this->revision())->assertForbidden();

            $this->assertSame($before, $proposal->fresh()->getAttributes());
        }
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('actions')]
    public function test_another_members_proposal_answers_404_and_stays_unchanged(string $action): void
    {
        $owner = User::factory()->create();
        $proposal = $this->mine($owner);
        $other = User::factory()->withRoles(Role::LectureTeam, Role::Admin)->create();
        $before = $proposal->fresh()->getAttributes();

        $this->actingAs($other)->post($this->address($action, $proposal->id), $this->revision())->assertNotFound();

        $this->assertSame($before, $proposal->fresh()->getAttributes());
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('actions')]
    public function test_a_guest_proposal_with_the_same_address_answers_404_and_stays_unchanged(string $action): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => null, 'email' => $member->email, 'step' => 1, 'outcome' => 'needs_changes', 'outcome_at' => now()]);
        $before = $proposal->fresh()->getAttributes();

        $this->actingAs($member)->post($this->address($action, $proposal->id), $this->revision())->assertNotFound();

        $this->assertSame($before, $proposal->fresh()->getAttributes());
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('actions')]
    public function test_an_unknown_or_non_numeric_id_answers_404(string $action): void
    {
        $member = User::factory()->create();
        $this->mine($member);

        foreach (['999999', 'abc', '1.5', '-1', '1%20or%201'] as $id) {
            $this->actingAs($member)->post($this->address($action, $id), $this->revision())->assertNotFound();
        }
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('actions')]
    public function test_the_owner_passes(string $action): void
    {
        $member = User::factory()->create();
        $proposal = $this->mine($member);
        if ($action === 'withdraw') {
            $proposal->forceFill(['outcome' => null, 'outcome_at' => null])->save();
        }

        $this->actingAs($member)->post($this->address($action, $proposal->id), $this->revision())
            ->assertRedirect('/teaching/my-lectures#proposal-'.$proposal->id);

        $this->assertSame(1, TeachingLog::count());
    }

    #[DataProvider('actions')]
    public function test_a_get_on_the_action_addresses_is_not_allowed(string $action): void
    {
        $member = User::factory()->create();
        $proposal = $this->mine($member);

        $this->actingAs($member)->get($this->address($action, $proposal->id))->assertStatus(405);
    }

    public function test_the_member_limit_is_30_a_minute_per_member(): void
    {
        $member = User::factory()->create();
        $proposal = LectureProposal::factory()->create(['user_id' => $member->id, 'step' => 4]);

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($member)->post($this->address('withdraw', $proposal->id))->assertRedirect();
        }
        $this->actingAs($member)->post($this->address('withdraw', $proposal->id))->assertStatus(429);
        // Another member is not affected.
        $this->actingAs(User::factory()->create())->post($this->address('withdraw', $proposal->id))->assertNotFound();
    }

    public function test_the_member_routes_have_the_checks(): void
    {
        foreach (['teaching.my-lectures.withdraw', 'teaching.my-lectures.revise'] as $name) {
            $route = $this->app['router']->getRoutes()->getByName($name);
            $this->assertContains('auth', $route->gatherMiddleware());
            $this->assertContains('can:use-member-area', $route->gatherMiddleware());
            $this->assertSame('[0-9]{1,18}', $route->wheres['id']);
        }
    }
}
